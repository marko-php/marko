---
title: File Storage
description: Store and retrieve files with pluggable backends --- local disk, Amazon S3, or custom drivers.
---

Marko's filesystem packages provide a unified API for storing and retrieving files across different backends. Code against `FilesystemInterface` for single-disk usage, or use `FilesystemManagerInterface` to work with multiple disks simultaneously. Swap from local storage to S3 by changing configuration --- no application code changes needed.

## Setup

Install the core filesystem package along with one or more drivers:

```bash
# Local filesystem (stores files on disk)
composer require marko/filesystem marko/filesystem-local

# Amazon S3 / S3-compatible storage
composer require marko/filesystem marko/filesystem-s3
```

Configure your disks in the filesystem config file:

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

The `default` key determines which disk is used when you inject `FilesystemInterface` directly. The local driver accepts relative or absolute paths --- relative paths resolve from the project root.

## Reading and Writing Files

Inject `FilesystemInterface` for default disk operations:

```php title="app/blog/src/Service/DocumentService.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use Marko\Filesystem\Contracts\FilesystemInterface;

readonly class DocumentService
{
    public function __construct(
        private FilesystemInterface $filesystem,
    ) {}

    public function save(
        string $name,
        string $contents,
    ): void {
        $this->filesystem->write("documents/$name", $contents);
    }

    public function load(string $name): string
    {
        return $this->filesystem->read("documents/$name");
    }

    public function remove(string $name): void
    {
        $this->filesystem->delete("documents/$name");
    }
}
```

### Common File Operations

```php
use Marko\Filesystem\Contracts\FilesystemInterface;

// Write a file (creates parent directories automatically)
$filesystem->write('reports/q1.pdf', $contents);

// Write with visibility
$filesystem->write('reports/q1.pdf', $contents, ['visibility' => 'public']);

// Append to a file
$filesystem->append('logs/activity.log', $entry);

// Read file contents
$contents = $filesystem->read('reports/q1.pdf');

// Read as a stream (for large files)
$stream = $filesystem->readStream('backups/database.sql');

// Write from a stream
$filesystem->writeStream('backups/copy.sql', $stream);

// Check existence
$filesystem->exists('reports/q1.pdf');    // bool
$filesystem->isFile('reports/q1.pdf');    // bool
$filesystem->isDirectory('reports');      // bool

// Copy and move
$filesystem->copy('reports/q1.pdf', 'archive/q1.pdf');
$filesystem->move('reports/draft.pdf', 'reports/final.pdf');

// Delete a file
$filesystem->delete('reports/draft.pdf');

// File metadata
$filesystem->size('reports/q1.pdf');         // int (bytes)
$filesystem->lastModified('reports/q1.pdf'); // int (Unix timestamp)
$filesystem->mimeType('reports/q1.pdf');     // string (e.g., 'application/pdf')
```

### File Information

The `info()` method returns a `FileInfo` value object with full metadata:

```php
use Marko\Filesystem\Contracts\FilesystemInterface;

$info = $filesystem->info('reports/q1.pdf');

$info->path;          // 'reports/q1.pdf'
$info->size;          // 524288
$info->lastModified;  // 1710288000
$info->mimeType;      // 'application/pdf'
$info->isDirectory;   // false
$info->visibility;    // 'public', 'private' or null (not known)

// Convenience methods
$info->isFile();      // true
$info->isPublic();    // true if visibility is 'public'
$info->isPrivate();   // true if visibility is 'private'
$info->basename();    // 'q1.pdf'
$info->extension();   // 'pdf'
$info->directory();   // 'reports'
```

When the visibility is `null`, both `isPublic()` and `isPrivate()` are `false`.

## Working with Directories

```php
use Marko\Filesystem\Contracts\FilesystemInterface;

// Create a directory
$filesystem->makeDirectory('uploads/images');

// List directory contents
$listing = $filesystem->listDirectory('uploads');

// Get only files
foreach ($listing->files() as $entry) {
    $entry->path;         // e.g., 'uploads/photo.jpg'
    $entry->size;         // int (bytes)
    $entry->lastModified; // int (Unix timestamp)
}

// Get only subdirectories
foreach ($listing->directories() as $entry) {
    $entry->path;         // e.g., 'uploads/images'
    $entry->isDirectory;  // true
}

// Iterate over all entries
foreach ($listing->entries() as $entry) {
    if ($entry->isFile()) {
        // process file
    }
}

// Delete a directory and all its contents
$filesystem->deleteDirectory('uploads/temp');
```

## Visibility

Visibility controls who can access a file. The local driver maps visibility to Unix permissions, while the S3 driver uses ACLs:

```php
use Marko\Filesystem\Contracts\FilesystemInterface;

// Set visibility
$filesystem->setVisibility('reports/q1.pdf', 'public');
$filesystem->setVisibility('reports/q1.pdf', 'private');

// Check visibility
$visibility = $filesystem->visibility('reports/q1.pdf'); // 'public' or 'private'
```

| Driver | Public | Private |
|---|---|---|
| Local (files) | `0644` | `0600` |
| Local (directories) | `0755` | `0700` |
| S3 | `public-read` ACL | `private` ACL |

### Public Storage Symlink

To serve files from the `public` disk via the web, create a symlink from your web root:

```bash
marko storage:link
```

This creates `public/storage` pointing to `storage/public`, making files in the public disk accessible via URL.

## Multiple Disks

Use `FilesystemManagerInterface` when you need to work with more than one disk:

```php title="app/blog/src/Service/MediaService.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use Marko\Filesystem\Contracts\FilesystemManagerInterface;

readonly class MediaService
{
    public function __construct(
        private FilesystemManagerInterface $filesystemManager,
    ) {}

    public function upload(
        string $path,
        string $contents,
    ): void {
        $this->filesystemManager->disk('s3')->write($path, $contents);
    }

    public function getLocalFile(string $path): string
    {
        return $this->filesystemManager->disk('local')->read($path);
    }

    public function moveToArchive(string $path): void
    {
        $contents = $this->filesystemManager->disk('s3')->read($path);
        $this->filesystemManager->disk('local')->write("archive/$path", $contents);
        $this->filesystemManager->disk('s3')->delete($path);
    }
}
```

Calling `disk()` with no argument returns the default disk --- the same one injected for `FilesystemInterface`.

## URLs and Direct Uploads

A disk can give out a public URL, a temporary download URL, and part URLs for uploads straight from the browser. Public URLs are specific to S3. The other two are capabilities: ask the manager for them, and do not check the class of the disk. They work on S3 and on a local disk with `signed_urls`:

```php
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;
use Time\Duration;

/** @var S3Filesystem $s3 */
$s3 = $this->filesystemManager->disk('s3');

// Public URL (S3 only)
$url = $s3->url('images/photo.jpg');

// Temporary download URL, on any disk that can make one
$tempUrl = $this->filesystemManager
    ->capability(TemporaryUrlInterface::class, 's3')
    ->temporaryUrl('private/report.pdf', Duration::fromHours(1));
```

`capability()` throws `UnsupportedFilesystemFeatureException` when the disk cannot do it. To let a browser upload a large file in parts, see [Direct Uploads](/docs/packages/filesystem/#direct-uploads). To read part of a file, see [Reading a Byte Range](/docs/packages/filesystem/#reading-a-byte-range).

The public URL format depends on your configuration:

- **Custom `url`** --- uses the configured base URL directly
- **Custom `endpoint` with path-style** --- uses the endpoint with the bucket in the path
- **Default** --- standard S3 format: `https://{bucket}.s3.{region}.amazonaws.com/{key}`

### S3-Compatible Services

MinIO, DigitalOcean Spaces, Cloudflare R2, and other S3-compatible services work by adding `endpoint` and `path_style_endpoint` to the config:

```php title="config/filesystem.php"
'minio' => [
    'driver' => 's3',
    'bucket' => Env::string('MINIO_BUCKET', ''),
    'region' => Env::string('MINIO_REGION', ''),
    'key' => Env::string('MINIO_KEY', ''),
    'secret' => Env::string('MINIO_SECRET', ''),
    'endpoint' => Env::string('MINIO_ENDPOINT', ''),
    'path_style_endpoint' => true,
],
```

## Customization

### Swapping Backends

Change your default disk from local to S3 by updating the config:

```php title="config/filesystem.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'default' => 's3',
    'disks' => [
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

No application code changes are needed --- any class injecting `FilesystemInterface` automatically uses the new backend.

### Creating a Custom Driver

Build a custom filesystem driver by implementing `FilesystemDriverFactoryInterface` and marking it with the `#[FilesystemDriver]` attribute:

```php title="packages/filesystem-ftp/src/Factory/FtpFilesystemFactory.php"
<?php

declare(strict_types=1);

namespace Vendor\Filesystem\Ftp\Factory;

use Marko\Filesystem\Attributes\FilesystemDriver;
use Marko\Filesystem\Contracts\FilesystemDriverFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;

#[FilesystemDriver('ftp')]
class FtpFilesystemFactory implements FilesystemDriverFactoryInterface
{
    public function create(array $config): FilesystemInterface
    {
        // Build and return your FTP filesystem implementation
        return new FtpFilesystem(
            host: $config['host'],
            username: $config['username'],
            password: $config['password'],
        );
    }
}
```

The `#[FilesystemDriver('ftp')]` attribute registers the factory under the `ftp` driver name. Marko discovers it automatically from your module's `src` directory. Then configure it like any other disk:

```php title="config/filesystem.php"
'ftp' => [
    'driver' => 'ftp',
    'host' => Env::string('FTP_HOST', ''),
    'username' => Env::string('FTP_USER', ''),
    'password' => Env::string('FTP_PASS', ''),
],
```

### Extending an Existing Driver

Use a Preference to wrap or extend an existing driver:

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
        // Log write operation before delegating
        return parent::write($path, $contents, $options);
    }

    public function writeStream(
        string $path,
        mixed $resource,
        array $options = [],
    ): bool {
        // writeStream() does not call write(): log it here too
        return parent::writeStream($path, $resource, $options);
    }
}
```

Override `writeStream()` as well as `write()`: the local driver's `writeStream()` does not call `write()`. A Preference or plugin that changes what `readStream()` returns also applies to range requests on a local disk, if the stream can seek. On S3 it must cover `readRange()` too. See the customization sections of the [local](/docs/packages/filesystem-local/#customization) and [S3](/docs/packages/filesystem-s3/#customization) drivers.

## Testing

`FilesystemInterface` is injected, so a test can pass another disk. `FakeFilesystem` from [`marko/testing`](/docs/packages/testing/#fakefilesystem) keeps the files in memory and follows the same rules as the real drivers:

```php
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeFilesystem;

$disk = new FakeFilesystem(new FakeClock(), false);

$service = new DocumentService($disk);
$service->save('report.pdf', 'contents');

$disk->assertContent('documents/report.pdf', 'contents');
```

In a test that boots your application, put the fake in place of a disk with `FilesystemManagerInterface::useDisk()`.

For code that asks a disk for [temporary URLs, ranged reads or direct uploads](/docs/packages/filesystem/#optional-capabilities), name those contracts:

```php
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeFilesystem;

$disk = new FakeFilesystem(
    new FakeClock(),
    false,
    [TemporaryUrlInterface::class],
);
$container->get(FilesystemManagerInterface::class)->useDisk('s3', $disk);
```

See [FakeFilesystem](/docs/packages/testing/#temporary-urls-ranged-reads-and-direct-uploads) for the URLs it builds and for sending the parts of an upload. To test against real files, use `LocalFilesystem` with a temporary directory as its `basePath`.

## Next Steps

- [marko/filesystem reference](/docs/packages/filesystem/) --- full API and configuration details
- [marko/filesystem-local reference](/docs/packages/filesystem-local/) --- local driver specifics
- [marko/filesystem-s3 reference](/docs/packages/filesystem-s3/) --- S3 driver, URL generation, and pre-signed URLs
- [Testing](/docs/guides/testing/) --- testing strategies and fakes
