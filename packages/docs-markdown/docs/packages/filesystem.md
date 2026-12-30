---
title: marko/filesystem
description: Interfaces for file storage — defines how files are read, written, and organized across any storage backend.
---

Interfaces for file storage --- defines how files are read, written, and organized across any storage backend. Filesystem provides the contracts and infrastructure for Marko's file storage system. Type-hint against `FilesystemInterface` for single-disk usage, or `FilesystemManagerInterface` to work with multiple disks (local, S3, etc.) simultaneously. Defines the optional capabilities a disk may have (byte-range reads, temporary download URLs, direct uploads) and a way to ask for them without checking a driver class. Includes the path rules every driver shares (`PathNormalizer`), driver discovery via the `#[FilesystemDriver]` attribute, a `storage:link` CLI command, and value objects for file metadata.

**This package defines contracts only.** Install a driver for implementation:

- [`marko/filesystem-local`](/docs/packages/filesystem-local/) --- Local disk storage
- [`marko/filesystem-s3`](/docs/packages/filesystem-s3/) --- Amazon S3 / S3-compatible storage

## Installation

```bash
composer require marko/filesystem
```

Note: You typically install a driver package (like `marko/filesystem-local`) which requires this automatically.

## Usage

### Type-Hinting the Filesystem

Inject `FilesystemInterface` for default disk operations:

```php title="app/files/src/Service/DocumentService.php"
<?php

declare(strict_types=1);

namespace App\Files\Service;

use Marko\Filesystem\Contracts\FilesystemInterface;

class DocumentService
{
    public function __construct(
        private FilesystemInterface $filesystem,
    ) {}

    public function saveDocument(
        string $name,
        string $contents,
    ): void {
        $this->filesystem->write("documents/$name", $contents);
    }

    public function getDocument(
        string $name,
    ): string {
        return $this->filesystem->read("documents/$name");
    }
}
```

### Working with Multiple Disks

Inject `FilesystemManagerInterface` to access different storage backends. It is bound to `FilesystemManager`:

```php title="app/files/src/Service/MediaService.php"
<?php

declare(strict_types=1);

namespace App\Files\Service;

use Marko\Filesystem\Contracts\FilesystemManagerInterface;

class MediaService
{
    public function __construct(
        private FilesystemManagerInterface $filesystemManager,
    ) {}

    public function upload(
        string $path,
        string $contents,
    ): void {
        // Write to the configured S3 disk
        $this->filesystemManager->disk('s3')->write($path, $contents);
    }

    public function getLocalFile(
        string $path,
    ): string {
        // Read from local disk
        return $this->filesystemManager->disk('local')->read($path);
    }
}
```

Calling `disk()` with no argument returns the default disk. The default disk is built once and cached under its configured name, so `disk()` and `disk('local')` return the same instance when `local` is the default.

### Replacing a Disk

`useDisk()` puts a disk instance in place for a disk name for the rest of the process, whether or not that disk was already built. Pass `null` to replace the default disk; `FilesystemInterface` forwards to the default disk, so it then resolves to the replacement too:

```php
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeFilesystem;

$fake = new FakeFilesystem(new FakeClock(), false);

$container->get(FilesystemManagerInterface::class)->useDisk('s3', $fake);
```

This is how tests put [`FakeFilesystem`](/docs/packages/testing/#fakefilesystem) in front of code that writes to a named disk. `useDisk(null, ...)` and `useDisk('<default disk name>', ...)` replace the same entry.

:::caution[Plugins run twice on the injected filesystem]
A plugin on `FilesystemInterface` runs for the injected default filesystem, and again for the disk it passes the call to. A `#[Before]` plugin that rewrites a path must be safe to run twice, for example by skipping a path that already has the prefix. Otherwise, replace the driver with a Preference. On a disk taken from `FilesystemManagerInterface::disk()`, the plugin runs once.
:::

### Optional Capabilities

Not every disk can do everything. Three contracts describe what a driver may add to `FilesystemInterface`:

| Contract | What it gives you |
|---|---|
| `RangedReadInterface` | `readRange()` reads part of a file without reading the rest |
| `TemporaryUrlInterface` | `temporaryUrl()` builds a signed URL that downloads a file until it expires |
| `DirectUploadInterface` | A browser sends a large file in parts straight to storage |

Ask the manager for a capability by contract name. Do not check the disk's class:

```php title="app/files/src/Service/DownloadLinks.php"
<?php

declare(strict_types=1);

namespace App\Files\Service;

use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Time\Duration;

class DownloadLinks
{
    public function __construct(
        private FilesystemManagerInterface $filesystemManager,
    ) {}

    public function forReport(
        string $path,
    ): string {
        return $this->filesystemManager
            ->capability(TemporaryUrlInterface::class, 's3')
            ->temporaryUrl($path, Duration::fromMinutes(10));
    }
}
```

`capability()` takes the contract and a disk name (the default disk when `null`). It returns an object that implements the contract. When the disk's driver does not have the capability, it throws `UnsupportedFilesystemFeatureException`. The message names the disk and the contract.

Both bundled drivers have all three. The S3 driver has them always. The local driver has `RangedReadInterface` always, and the other two when the disk has `signed_urls` switched on (see [`marko/filesystem-local`](/docs/packages/filesystem-local/#signed-urls-and-direct-uploads)).

A disk you put in place with `useDisk()` answers for itself: it implements the contract, or it implements `DiskCapabilityFactoryInterface` and builds the capability. If it does neither, `capability()` throws, even when the driver of that disk would have it. In tests, [`FakeFilesystem`](/docs/packages/testing/#fakefilesystem) has the capabilities you name.

:::note[The injected FilesystemInterface]
The `FilesystemInterface` you get by injection is a `DefaultFilesystem`. It forwards every call to the default disk. It always implements `RangedReadInterface`, so `instanceof RangedReadInterface` is always `true` on it. When the default disk cannot read ranges, `readRange()` throws `UnsupportedFilesystemFeatureException`. To find out whether the disk really can, call `capability(RangedReadInterface::class)`. The other two capabilities are not forwarded: get them from `capability()`.
:::

### Reading a Byte Range

```php
use Marko\Filesystem\Contracts\RangedReadInterface;

$ranged = $this->filesystemManager->capability(RangedReadInterface::class, 'videos');

foreach ($ranged->readRange('clips/intro.mp4', offset: 1_000_000, length: 65_536) as $chunk) {
    echo $chunk;
}
```

`readRange()` returns chunks (`iterable<string>`), in order. It opens the file when you call it, not when you first read a chunk. A missing file or a bad range throws before you send any output:

- A missing file throws `FileNotFoundException`.
- An offset below 0, a length below 1, or an offset at or past the end of the file throws `FileRangeException`.
- A length that reaches past the end stops at the end.
- A source that ends before the range does throws `FileRangeException` while you read the chunks.

With no `length`, it reads to the end of the file. The S3 driver sends an HTTP `Range` request. The local driver seeks.

### Direct Uploads

A direct upload lets a browser send a large file to storage in parts. On S3 the parts go to the bucket and never pass through PHP. On a local disk each part is one small request to your app, so the file can be much larger than `post_max_size`. The flow:

1. Your code checks that the visitor may upload and that the size is allowed.
2. `beginUpload()` starts the upload and returns an `UploadSession`.
3. Your code keeps the session on the server and gives the browser one `partUrl()` per part.
4. The browser sends each part with `PUT`.
5. `completeUpload()` joins the parts into the file.

The `UploadSession` (`path`, `id`, `size`, `partSize`) is server-side data. Keep it in the user's session or in your database. Never take it from the client: the client gets part URLs only. `beginUpload()` takes the exact size of the file and the size of each part. The last part is the rest. `partCount()` and `partLength($partNumber)` on the session give the layout.

Do these checks before `beginUpload()`. The disk does not know your rules:

- The visitor is logged in and may upload to this path.
- The size is one you accept.
- The path is one you chose. Do not build it from a client file name.

```php title="app/files/src/Service/VideoUploads.php"
<?php

declare(strict_types=1);

namespace App\Files\Service;

use InvalidArgumentException;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Values\UploadSession;
use Marko\Session\Contracts\SessionInterface;
use Time\Duration;

class VideoUploads
{
    private const int PART_SIZE = 8 * 1024 * 1024;

    private const int MAX_SIZE = 2 * 1024 * 1024 * 1024;

    public function __construct(
        private FilesystemManagerInterface $filesystemManager,
        private SessionInterface $session,
    ) {}

    /**
     * @return list<string> One URL per part, in order
     */
    public function begin(
        int $size,
    ): array {
        if ($size > self::MAX_SIZE) {
            throw new InvalidArgumentException('Videos can be at most 2 GiB');
        }

        $uploads = $this->uploads();
        $path = 'videos/' . bin2hex(random_bytes(16)) . '.mp4';
        $upload = $uploads->beginUpload($path, $size, self::PART_SIZE);

        $this->session->set('video_upload', [
            'path' => $upload->path,
            'id' => $upload->id,
            'size' => $upload->size,
            'partSize' => $upload->partSize,
        ]);

        $urls = [];

        for ($part = 1; $part <= $upload->partCount(); $part++) {
            $urls[] = $uploads->partUrl($upload, $part, Duration::fromHours(1));
        }

        return $urls;
    }

    public function complete(): void
    {
        $this->uploads()->completeUpload($this->storedSession());
        $this->session->remove('video_upload');
    }

    public function abort(): void
    {
        $this->uploads()->abortUpload($this->storedSession());
        $this->session->remove('video_upload');
    }

    private function uploads(): DirectUploadInterface
    {
        return $this->filesystemManager->capability(DirectUploadInterface::class, 'videos');
    }

    private function storedSession(): UploadSession
    {
        $data = $this->session->get('video_upload');

        return new UploadSession($data['path'], $data['id'], $data['size'], $data['partSize']);
    }
}
```

The browser slices the file and sends each slice with `PUT`:

```javascript
async function sendFile(file, urls, partSize) {
  for (let i = 0; i < urls.length; i++) {
    const start = i * partSize;
    const end = Math.min(start + partSize, file.size);

    const response = await fetch(urls[i], {
      method: 'PUT',
      body: file.slice(start, end),
      credentials: 'omit',
    });

    if (!response.ok) {
      throw new Error(`Part ${i + 1} failed with status ${response.status}`);
    }
  }
}
```

Three details matter:

- **Always `slice()`, also for a one-part upload.** A `Blob` made by `slice()` sends no `Content-Type`. The `File` itself sends its own type, for example `application/json`, and the local driver answers a JSON, form or multipart body with `415`.
- **`credentials: 'omit'`** keeps the part requests out of the visitor's session. For S3 it also keeps the CORS rule simple.
- **Check `response.ok`.** A part that fails is sent again with the same URL, until it expires.

When all parts are sent, the browser tells your app, and your app calls `completeUpload()`. It returns the `FileInfo` of the new file. An empty file is not uploaded: write it with `write()`.

`completeUpload()` asks the storage which parts arrived. A missing part throws `UploadException`, and so does a part of the wrong length. A refused completion leaves the upload open, on both drivers. Send the part again and complete again, or call `abortUpload()`. `abortUpload()` drops the upload and the parts received so far. After a successful `completeUpload()` the session is used up. If the file is stored but its information cannot be read, `completeUpload()` throws `UploadStoredException`: the upload succeeded, so do not complete it again; read the file with `info()`.

A `partUrl()` is a credential. Do not log it. Its lifetime is at most 7 days.

### Writing a Driver With Capabilities

A driver factory that builds capabilities implements `DiskCapabilityFactoryInterface` next to `FilesystemDriverFactoryInterface`:

```php title="app/files/src/Filesystem/FtpFilesystemFactory.php"
<?php

declare(strict_types=1);

namespace App\Files\Filesystem;

use Marko\Filesystem\Attributes\FilesystemDriver;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\DiskCapabilityFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemDriverFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;

#[FilesystemDriver('ftp')]
class FtpFilesystemFactory implements DiskCapabilityFactoryInterface, FilesystemDriverFactoryInterface
{
    public function create(array $config): FilesystemInterface
    {
        // Build and return the disk
    }

    public function createCapability(
        string $capability,
        string $diskName,
        FilesystemInterface $disk,
        array $config,
    ): ?object {
        if ($capability === DirectUploadInterface::class) {
            return new FtpDirectUpload($diskName, $disk);
        }

        return null;
    }
}
```

The manager calls `createCapability()` only when the disk object does not implement the contract itself. Return `null` for a capability the driver does not have: the manager then throws `UnsupportedFilesystemFeatureException`. Return an object that implements the requested contract, or the manager throws a `FilesystemException`. The manager builds each capability once per disk and keeps it. A driver whose disk class implements the contracts needs no `DiskCapabilityFactoryInterface`. A disk put in place with `useDisk()` can implement it too; `$config` is then an empty array.

### Path Rules

Every driver normalizes paths with the same `PathNormalizer`:

- Paths are relative to the disk root. Empty and `.` segments are dropped, so `/docs//a.txt` and `./docs/a.txt` both mean `docs/a.txt`, and `''`, `/` and `.` mean the root.
- A `..` segment throws `PathException::traversalAttempt()`. `..` inside a name (`notes..txt`) is allowed.
- A NUL byte throws `PathException::invalidPath()`.
- Backslashes follow the driver's `BackslashPolicy`: the local driver translates them into `/` (`BackslashPolicy::Translate`), the S3 driver rejects them (`BackslashPolicy::Reject`).
- `deleteDirectory()` refuses the disk root with `PathException::rootDeletion()` (`normalizeForDeletion()`).

A custom driver builds the normalizer with the policy it needs and calls it on every path:

```php
use Marko\Filesystem\Path\BackslashPolicy;
use Marko\Filesystem\Path\PathNormalizer;

$normalizer = new PathNormalizer(BackslashPolicy::Reject);

$normalizer->normalize('/docs/./a.txt');      // 'docs/a.txt'
$normalizer->normalizeForDeletion('uploads'); // 'uploads'
$normalizer->normalizeForDeletion('/');       // throws PathException
```

### Configuration

Configure disks in your config file:

```php title="config/filesystem.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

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
        's3' => [
            'driver' => 's3',
            'bucket' => Env::string('AWS_BUCKET', ''),
            'region' => Env::string('AWS_DEFAULT_REGION', ''),
            'key' => Env::string('AWS_ACCESS_KEY_ID', ''),
            'secret' => Env::string('AWS_SECRET_ACCESS_KEY', ''),
        ],
    ],
];
```

The `FilesystemConfig` class provides typed access to filesystem configuration values:

```php title="app/files/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Files\Service;

use Marko\Filesystem\Config\FilesystemConfig;

class MyService
{
    public function __construct(
        private FilesystemConfig $filesystemConfig,
    ) {}

    public function setup(): void
    {
        $defaultDisk = $this->filesystemConfig->defaultDisk();
        $diskConfig = $this->filesystemConfig->getDisk('local');
    }
}
```

### File Information

Get metadata about files using the `FileInfo` value object:

```php
use Marko\Filesystem\Contracts\FilesystemInterface;

$info = $this->filesystem->info('documents/report.pdf');
$info->path;          // Relative path
$info->size;          // Bytes
$info->lastModified;  // Unix timestamp
$info->mimeType;      // e.g., 'application/pdf'
$info->isDirectory;   // false
$info->visibility;    // 'public', 'private' or null (not known)
```

`FileInfo` also provides convenience methods:

```php
$info->isFile();      // true if not a directory
$info->isPublic();    // true if visibility is 'public'
$info->isPrivate();   // true if visibility is 'private'
$info->basename();    // 'report.pdf'
$info->extension();   // 'pdf'
$info->directory();   // 'documents'
```

When the visibility is `null`, both `isPublic()` and `isPrivate()` are `false`.

### Directory Listing

```php
use Marko\Filesystem\Contracts\FilesystemInterface;

$listing = $this->filesystem->listDirectory('uploads');

foreach ($listing->files() as $entry) {
    $entry->path;         // Relative path
    $entry->size;         // Bytes
    $entry->lastModified; // Unix timestamp
}

foreach ($listing->directories() as $entry) {
    $entry->path;
}
```

In JSON, a listing is a list of all its entries, each with `path`, `isDirectory`, `size` and `lastModified`.

## CLI Commands

| Command | Description |
|---------|-------------|
| `marko storage:link` | Create `public/storage` symlink to `storage/public` |

## API Reference

### FilesystemInterface

```php
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Values\FileInfo;
use Marko\Filesystem\Contracts\DirectoryListingInterface;

public function exists(string $path): bool;
public function isFile(string $path): bool;
public function isDirectory(string $path): bool;
public function info(string $path): FileInfo;
public function read(string $path): string;
public function readStream(string $path): mixed;
public function write(
    string $path,
    string $contents,
    array $options = [],
): bool;
public function writeStream(
    string $path,
    mixed $resource,
    array $options = [],
): bool;
public function append(
    string $path,
    string $contents,
): bool;
public function delete(string $path): bool;
public function copy(
    string $source,
    string $destination,
): bool;
public function move(
    string $source,
    string $destination,
): bool;
public function size(string $path): int;
public function lastModified(string $path): int;
public function mimeType(string $path): string;
public function listDirectory(string $path = '/'): DirectoryListingInterface;
public function makeDirectory(string $path): bool;
public function deleteDirectory(string $path): bool;
public function setVisibility(
    string $path,
    string $visibility,
): bool;
public function visibility(string $path): string;
```

### FilesystemManagerInterface

Bound to `FilesystemManager`.

```php
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;

public function disk(?string $name = null): FilesystemInterface;
public function useDisk(
    ?string $name,
    FilesystemInterface $disk,
): void;
public function capability(
    string $capability,
    ?string $disk = null,
): object;
```

`capability()` returns an instance of the contract you pass, and throws `UnsupportedFilesystemFeatureException` when the disk does not have it.

### RangedReadInterface

```php
use Marko\Filesystem\Contracts\RangedReadInterface;

/** @return iterable<string> */
public function readRange(
    string $path,
    int $offset,
    ?int $length = null,
): iterable;
```

### TemporaryUrlInterface

```php
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Time\Duration;

public function temporaryUrl(
    string $path,
    Duration $expiration,
): string;
```

For downloads only. The expiration must be positive and at most 7 days; anything else throws `FilesystemException`. The URL is a credential: do not log it.

### DirectUploadInterface

```php
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Values\FileInfo;
use Marko\Filesystem\Values\UploadSession;
use Time\Duration;

public function beginUpload(
    string $path,
    int $size,
    int $partSize,
): UploadSession;
public function partUrl(
    UploadSession $session,
    int $partNumber,
    Duration $expiration,
): string;
public function completeUpload(UploadSession $session): FileInfo;
public function abortUpload(UploadSession $session): void;
```

### UploadSession

A readonly value with `path`, `id`, `size` and `partSize`. The constructor throws `UploadException` for a size or part size below 1. `partCount()` gives the number of parts. `partLength(int $partNumber)` gives the length of one part and throws `UploadException` for a number outside 1 to `partCount()`.

### DiskCapabilityFactoryInterface

```php
use Marko\Filesystem\Contracts\DiskCapabilityFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;

public function createCapability(
    string $capability,
    string $diskName,
    FilesystemInterface $disk,
    array $config,
): ?object;
```

### PathNormalizer

```php
use Marko\Filesystem\Path\BackslashPolicy;
use Marko\Filesystem\Path\PathNormalizer;

public function __construct(BackslashPolicy $backslashes);
public function normalize(string $path): string;
public function normalizeForDeletion(string $path): string;
```

`BackslashPolicy` has two cases: `Translate` and `Reject`.

### FilesystemDriverFactoryInterface

```php
use Marko\Filesystem\Contracts\FilesystemDriverFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;

public function create(array $config): FilesystemInterface;
```

### FilesystemConfig

```php
use Marko\Filesystem\Config\FilesystemConfig;

public function defaultDisk(): string;
public function getDisk(string $name): array;
```

### Exceptions

| Exception | Description |
|-----------|-------------|
| `FilesystemException` | Base exception for all filesystem errors --- includes `getContext()` and `getSuggestion()` methods |
| `FileNotFoundException` | Thrown when a requested file does not exist |
| `PathException` | Thrown for path traversal attempts, invalid paths, paths that escape the disk root via symlinks, or attempts to delete the disk root |
| `PermissionException` | Thrown when read, write, or delete permissions are insufficient, or when a delete, copy, move or directory call fails. The context holds the operating system's reason. When PHP reported the failure as a `StreamException`, it is the `previous` |
| `FileRangeException` | Thrown by `readRange()` for a negative offset, a length below 1, an offset at or past the end, or a source that ends before the range does |
| `UnsupportedFilesystemFeatureException` | Thrown by `capability()` when the disk's driver does not have the capability. It implements `UnsupportedFeatureExceptionInterface` and names the disk and the contract |
| `UploadException` | Thrown for a bad size, part size or part number, for missing or wrong-length parts at `completeUpload()`, and for limits of the driver |
| `UploadNotFoundException` | An `UploadException` for an upload that was completed, aborted, or removed for being idle. The HTTP layer answers it with a `404` |
| `UploadStoredException` | A `FilesystemException`, not an `UploadException`: the upload finished and the file is stored, but its information could not be read. Do not complete the upload again; read the file with `info()` |
