---
title: marko/filesystem-local
description: Local filesystem driver — reads and writes files on disk with path traversal protection and atomic writes.
---

Local filesystem driver --- reads and writes files on disk with path traversal protection and atomic writes. Stores files on the server's disk using atomic writes (temp file + rename) to prevent corruption. Paths are validated against directory traversal attacks. Visibility maps to Unix file permissions (public: 0644/0755, private: 0600/0700). MIME types are detected via the `fileinfo` extension.

Implements `FilesystemInterface` and `RangedReadInterface` from [`marko/filesystem`](/docs/packages/filesystem/). With `signed_urls` switched on for a disk, it also gives that disk `TemporaryUrlInterface` and `DirectUploadInterface`.

## Installation

```bash
composer require marko/filesystem-local
```

This automatically installs `marko/filesystem`, `marko/routing` and `marko/config`. Requires the `ext-fileinfo` PHP extension.

## Configuration

Add a local disk to your filesystem config:

```php title="config/filesystem.php"
<?php

declare(strict_types=1);

return [
    'default' => 'local',
    'disks' => [
        'local' => [
            'driver' => 'local',
            'path' => 'storage/app',
        ],
        'public' => [
            'driver' => 'local',
            'path' => 'storage/public',
            'public' => true,
        ],
    ],
];
```

A relative `path` resolves against the project root (`ProjectPaths->base`), not the process working directory, so it lands in the same place under the CLI, PHP-FPM, CGI, and Apache `mod_php` (which run from `public/`). Absolute paths --- Unix (`/var/storage`), Windows drive (`C:\storage`), and UNC (`\\server\share`) --- are used as-is. Directories are created automatically on first write. Setting `public` to `true` makes new files world-readable by default.

## Usage

Once configured, inject `FilesystemInterface` as usual --- the local driver is used automatically:

```php title="app/reports/src/Service/ReportService.php"
<?php

declare(strict_types=1);

namespace App\Reports\Service;

use Marko\Filesystem\Contracts\FilesystemInterface;

class ReportService
{
    public function __construct(
        private FilesystemInterface $filesystem,
    ) {}

    public function generateReport(
        string $name,
        string $contents,
    ): void {
        $this->filesystem->write(
            "reports/$name.pdf",
            $contents,
            ['visibility' => 'private'],
        );
    }

    public function listReports(): array
    {
        $listing = $this->filesystem->listDirectory('reports');

        return $listing->files();
    }
}
```

### Visibility

Visibility controls Unix file permissions:

| Visibility | Files | Directories |
|---|---|---|
| `public` | 0644 | 0755 |
| `private` | 0600 | 0700 |

```php
use Marko\Filesystem\Contracts\FilesystemInterface;

// Assuming $filesystem is a FilesystemInterface instance
$filesystem->setVisibility('reports/summary.pdf', 'private');
$visibility = $filesystem->visibility('reports/summary.pdf');
```

### Ranged Reads

`readRange()` reads part of a file. It opens the file through `readStream()`, seeks to the offset, and returns chunks. The contract and its exceptions are on the [`marko/filesystem`](/docs/packages/filesystem/#reading-a-byte-range) page.

`writeStream()` copies the stream to a temporary file in chunks, then renames it into place. It does not read the whole stream into memory.

## Signed URLs and Direct Uploads

A local disk can hand out signed download URLs and let a browser upload a large file to it in parts. Both are off by default, because every signed URL of the app shares one key (`routing.signing.key`). You switch them on per disk:

```php title="config/filesystem.php"
'local' => [
    'driver' => 'local',
    'path' => 'storage/app',
    'signed_urls' => true,
    'uploads_path' => 'storage/uploads',
],
```

| Key | Description |
|---|---|
| `signed_urls` | `true` to give the disk `TemporaryUrlInterface` and `DirectUploadInterface`. Default: off |
| `uploads_path` | Directory for the parts of unfinished uploads. Resolved like `path`. Needed for direct uploads only |

Signed URLs are signed and served by [`marko/routing`](/docs/packages/routing/#signed-urls), which is installed with this package. The app also needs:

- `routing.url` (`APP_URL`), the base URL signed URLs are built on, and
- `routing.signing.key` (`URL_SIGNING_KEY`), at least 32 bytes.

Without `signed_urls`, `capability()` throws a `FilesystemException` that names the setting. Without `uploads_path`, temporary URLs work, and asking for `DirectUploadInterface` throws a `FilesystemException` that names the `uploads_path` setting.

```php
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Time\Duration;

$url = $this->filesystemManager
    ->capability(TemporaryUrlInterface::class, 'local')
    ->temporaryUrl('reports/q1.pdf', Duration::fromMinutes(10));
```

The expiration is 1 second to 7 days. The flow of a direct upload is on the [`marko/filesystem`](/docs/packages/filesystem/#direct-uploads) page.

### The routes

| Route | Name | Use |
|---|---|---|
| `GET /_storage/file` | `filesystem.local.file` | Download a file |
| `PUT /_storage/part` | `filesystem.local.part` | Receive one part of an upload |

Both routes are registered in every app that has `marko/filesystem-local`, and answer `404` for every disk without `signed_urls`.

The part route needs no CSRF token, so it works with `marko/security` installed. The signature in the URL is its credential. The route's own middleware checks it and answers the request before the CSRF check runs.

### What a signed URL covers

The signature covers the scheme, the host, the route, the disk, the path (or the upload id and part number) and the expiry. A URL for one file does not give access to another file or disk. A URL for a part works for that part of that upload only.

- A URL without `expires` is refused.
- The size is fixed by the session: a part must be exactly as long as `UploadSession::partLength()` says, or the request gets a `400`.
- The client cannot choose the content type. The driver detects it from the contents when the upload completes.
- The signature does not cover the HTTP method, but each route answers one method only.
- The URL is a credential. Do not log it.
- A file URL cannot reach anything inside `uploads_path`.

The URL parameters are `disk`, `path`, `upload`, `part` and `expires`. None of these names may be in `routing.signing.ignored_parameters`. Signing and serving throw a `FilesystemException` that names the parameter if one is. Parameters listed there are left out of the signature, which would let a holder of a URL change what it covers.

`routing.url` must be the host the visitor's page runs on. A part is sent from your page to that URL. On another host, the browser needs a CORS setup for the `PUT`.

Files are sent with `X-Content-Type-Options: nosniff` and `Cache-Control: private`, so a shared cache (CDN, proxy) does not keep a file and serve it after its URL expired. Active content (HTML, SVG, XML and JavaScript) is sent as an attachment, so a signed URL cannot run a script on your origin. The route answers `Range` and validator headers, like any [file response](/docs/packages/routing/#files-on-a-filesystem-disk).

### The part route

A part request is the raw bytes, sent with `PUT`. It answers:

| Status | Meaning |
|---|---|
| `204` | The part is stored |
| `400` | The body is not exactly the length the session gives for this part, or it is shorter than its `Content-Length` |
| `403` | The signature is wrong or the URL has expired |
| `404` | The upload or the part does not exist |
| `409` | Another request is writing this part. Send it again |
| `411` | The request has no `Content-Length` |
| `413` | The body is over `post_max_size` |
| `415` | The body is JSON, a form or multipart. Send raw bytes |

`post_max_size` must be at least the part size, or every full part gets a `413`. The limit holds for every request method. Under RoadRunner, `max_request_size` bounds the body instead.

### Where the parts live

The parts of an upload are kept in `uploads_path/<disk name>/`. `uploads_path`:

- Must not be inside `public/`, and must not be inside the root of a public disk. The disk would serve the parts. The factory throws if it is.
- Is checked per disk: by its path text, and by following symlinks (a path that reaches the `uploads_path` through a link, or in another letter case on macOS or Windows, is refused). Keep it outside the root of every other disk that has `signed_urls`, or a file URL of that disk could name the state of an upload. The file route refuses paths inside the `uploads_path` of its own disk only.
- Must support `flock()`. Some network mounts do not.
- Must be shared by all servers if you run several. A part can reach any server, and so can the completion. Use one directory they all see.

`completeUpload()` copies the joined parts to the disk with the disk's `writeStream()`. Path checks, visibility, plugins and Preferences apply. The upload needs twice the size of the file for a moment: the parts and the new file. After a successful copy the parts are removed.

A refused `completeUpload()` (a part missing, or of the wrong length) leaves the upload open. `abortUpload()` removes it.

An upload that nobody touched for 7 days is removed. The next `beginUpload()` on the same disk does it. Calling `partUrl()` and receiving a part both refresh the idle time. No part URL lives longer than 7 days, so no valid URL can point to an upload that was removed for being idle. There is no command to list or clear uploads.

## Customization

Replace the local filesystem with a Preference for custom behavior:

```php title="app/files/src/Filesystem/AuditedLocalFilesystem.php"
<?php

declare(strict_types=1);

namespace App\Files\Filesystem;

use Marko\Core\Attributes\Preference;
use Marko\Filesystem\Local\Filesystem\LocalFilesystem;

#[Preference(replaces: LocalFilesystem::class)]
readonly class AuditedLocalFilesystem extends LocalFilesystem
{
    public function write(
        string $path,
        string $contents,
        array $options = [],
    ): bool {
        // Log write operation...
        return parent::write($path, $contents, $options);
    }

    public function writeStream(
        string $path,
        mixed $resource,
        array $options = [],
    ): bool {
        // Log write operation: writeStream() does not call write()
        return parent::writeStream($path, $resource, $options);
    }
}
```

The replacement applies to every disk that uses the `local` driver. A replacement with its own constructor must keep the parameters the factory passes, `$basePath` and `$isPublic`, or building the disk throws an `ArgumentException`. Other parameters are autowired.

A Preference that overrides `write()` must override `writeStream()` too. `writeStream()` writes the file itself and does not call `write()`. Direct uploads finish through `writeStream()`, so a Preference that audits, encrypts or filters writes sees them only if it covers `writeStream()`.

A Preference or a plugin that changes what `readStream()` returns, for example to decrypt it, also applies to an HTTP range request. `FilesystemFileSource` answers that request with `readRange()`, and `readRange()` of a local disk opens the file through `readStream()`. Do not change the contents in `readRange()` as well, or it happens twice. The [S3 driver](/docs/packages/filesystem-s3/#customization) works differently: its `readRange()` does not call `readStream()`.

`readRange()` needs a stream that can seek and whose size `fstat()` reports, such as a file or a `php://temp` stream. If your `readStream()` returns a stream with a filter, or a pipe, `readRange()` throws a `FilesystemException`. Write the changed contents to `php://temp`, rewind it and return that.

The classes behind signed URLs and uploads are built with the same object factory, so a Preference replaces each of them. `LocalTemporaryUrls` takes `$diskName`. `LocalDirectUpload` takes `$diskName`, `$disk` and `$localUploadStore`. `LocalUploadStore` takes `$stateDirectory`. Keep those parameters in a replacement with its own constructor; the rest are autowired. The factory never returns a subclass of `LocalFilesystem` of its own.

## API Reference

Implements all methods from `FilesystemInterface`. See [`marko/filesystem`](/docs/packages/filesystem/) for the full contract.

### Key Methods

| Method | Description |
|---|---|
| `read(string $path): string` | Read file contents |
| `readStream(string $path): mixed` | Open a file as a readable stream |
| `write(string $path, string $contents, array $options = []): bool` | Write contents atomically (temp file + rename) |
| `writeStream(string $path, mixed $resource, array $options = []): bool` | Write from a stream resource, atomically and in chunks. Does not call `write()` |
| `readRange(string $path, int $offset, ?int $length = null): iterable` | Read a byte range as chunks (`RangedReadInterface`) |
| `append(string $path, string $contents): bool` | Append contents to a file with `LOCK_EX` |
| `delete(string $path): bool` | Delete a file (returns `true` if already missing) |
| `copy(string $source, string $destination): bool` | Copy a file to a new location |
| `move(string $source, string $destination): bool` | Move a file to a new location |
| `exists(string $path): bool` | Check if a file or directory exists |
| `isFile(string $path): bool` | Check if the path is a file |
| `isDirectory(string $path): bool` | Check if the path is a directory |
| `size(string $path): int` | Get file size in bytes |
| `lastModified(string $path): int` | Get last modified timestamp |
| `mimeType(string $path): string` | Detect MIME type via `fileinfo` |
| `info(string $path): FileInfo` | Get full file metadata (size, MIME type, visibility, last modified) |
| `listDirectory(string $path = '/'): DirectoryListingInterface` | List directory entries |
| `makeDirectory(string $path): bool` | Create a directory recursively |
| `deleteDirectory(string $path): bool` | Delete a directory and all its contents (symlinks inside are removed as links, never followed; the disk root itself is refused) |
| `setVisibility(string $path, string $visibility): bool` | Set file or directory permissions |
| `visibility(string $path): string` | Get current visibility (`public` or `private`) |

### Storage Details

- Writes use a temp file with `LOCK_EX` followed by an atomic `rename()` to prevent corruption.
- Paths follow the shared [path rules](/docs/packages/filesystem/#path-rules): backslashes are translated into `/`, empty and `.` segments are dropped, and a `..` segment or a NUL byte is rejected with a `PathException`.
- Paths that resolve through a symbolic link to a location outside the disk root are rejected with a `PathException`. Paths that do not exist yet are checked against the deepest directory that does.
- `deleteDirectory()` refuses any path that resolves to the disk root (`''`, `'/'`, `'.'`) with a `PathException`, and removes symbolic links it encounters without recursing into their targets.
- Missing parent directories are created automatically on write, copy, and move operations.
- `delete()`, `copy()`, `move()`, `makeDirectory()` and `deleteDirectory()` throw a `PermissionException` when the call fails. They don't return `false`. `copy()` and `move()` throw a `FileNotFoundException` when the source does not exist. The context names the reason. When PHP reported the failure as a `StreamException`, it is the `previous`. `deleteDirectory()` stops at the first entry it cannot remove. A path that another process already removed, or a directory that another process already created, is not a failure.
- `read()` throws a `FilesystemException` when the path is a directory, or when the read fails.
- MIME type detection uses `finfo_open(FILEINFO_MIME_TYPE)`, falling back to `application/octet-stream`.
- Visibility is determined by checking the world-readable bit on the file's permissions.
