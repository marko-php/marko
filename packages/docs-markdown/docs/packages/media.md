---
title: marko/media
description: Manage file uploads, storage, URL generation, and polymorphic entity attachments.
---

Manage file uploads and media --- handles validation, storage via any filesystem driver, URL generation, and polymorphic entity attachments. `marko/media` accepts uploaded files, validates them against configurable size and type constraints, writes them to a filesystem disk, and persists a `Media` entity to the database. URL generation turns stored paths into public URLs, and `AttachmentManager` associates any number of media items with any entity type via a polymorphic join table. Image processing (resize, crop, convert) is available by installing a driver package.

## Installation

```bash
composer require marko/media
```

`marko/media` needs a [filesystem driver](/docs/packages/filesystem/) and a [database driver](/docs/packages/database/) installed next to it, for example:

```bash
composer require marko/filesystem-local marko/database-mysql
```

### Database Tables

In development, `marko db:migrate` creates the `media` and `media_attachments` tables from the `Media` and `MediaAttachment` entities. The SQL below is a reference for the resulting schema (MySQL):

```sql
CREATE TABLE media (
    id                INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    filename          VARCHAR(255) NOT NULL DEFAULT '',
    original_filename VARCHAR(255) NOT NULL DEFAULT '',
    mime_type         VARCHAR(100) NOT NULL DEFAULT '',
    size              INT NOT NULL DEFAULT 0,
    disk              VARCHAR(50) NOT NULL DEFAULT '',
    path              VARCHAR(1000) NOT NULL DEFAULT '',
    metadata          TEXT NULL,
    created_at        VARCHAR(255) NULL,
    updated_at        VARCHAR(255) NULL
);

CREATE TABLE media_attachments (
    id              INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    media_id        INT NOT NULL DEFAULT 0,
    attachable_type VARCHAR(255) NOT NULL DEFAULT '',
    attachable_id   VARCHAR(255) NOT NULL DEFAULT '0'
);
```

## Usage

### Configuration

Publish the default configuration to `config/media.php`:

```php title="config/media.php"
<?php

declare(strict_types=1);

return [
    'disk'              => 'public',   // a disk name from config/filesystem.php
    'max_file_size'     => 10485760,   // 10 MB in bytes
    'allowed_mime_types' => [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
    ],
    'allowed_extensions' => [
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp',
    ],
    'mime_extension_map' => [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png'  => ['png'],
        'image/gif'  => ['gif'],
        'image/webp' => ['webp'],
    ],
];
```

`disk` names a disk from [`config/filesystem.php`](/docs/packages/filesystem/). Uploads are written to that disk, its name is recorded on `Media::$disk`, and public URLs are built from that disk's `url`. The default `public` disk stores files in `storage/public` and serves them at `/storage` (run `marko storage:link` to expose it). Point `disk` at a private disk such as `local` only if you serve media through your own controller via `MediaManagerInterface::retrieve()` --- `UrlGenerator` refuses to build a URL for a private disk.

The `MediaConfig` class gives typed access to these values as public properties:

```php title="app/web/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Media\Config\MediaConfig;

class MyService
{
    public function __construct(
        private MediaConfig $mediaConfig,
    ) {}

    public function setup(): void
    {
        $disk = $this->mediaConfig->disk;
        $maxSize = $this->mediaConfig->maxFileSize;
        $mimeTypes = $this->mediaConfig->allowedMimeTypes;
        $extensions = $this->mediaConfig->allowedExtensions;
        $mimeExtensionMap = $this->mediaConfig->mimeExtensionMap; // e.g. ['image/jpeg' => ['jpg', 'jpeg']]
    }
}
```

### Uploading a File

Build an `UploadedFile` value object from the PHP `$_FILES` superglobal and pass it to `MediaManager::upload()`:

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use Marko\Media\Contracts\MediaManagerInterface;
use Marko\Media\Value\UploadedFile;
use Marko\Media\Exceptions\UploadException;

class PostController
{
    public function __construct(
        private MediaManagerInterface $mediaManager,
    ) {}

    public function uploadAvatar(): void
    {
        $raw = $_FILES['avatar'];

        $file = new UploadedFile(
            $raw['name'],
            $raw['tmp_name'],
            $raw['type'],
            $raw['size'],
            pathinfo($raw['name'], PATHINFO_EXTENSION),
        );

        try {
            $media = $this->mediaManager->upload($file);
            // $media->id, $media->path, $media->mimeType etc. are now set
        } catch (UploadException $e) {
            // Validation failed: file too large, wrong type, or wrong extension
        }
    }
}
```

Before touching the file, `upload()` verifies that `tmpPath` really came from PHP's upload handling: under a web SAPI it must pass `is_uploaded_file()`, otherwise `UploadException` is thrown. Always build `UploadedFile` from `$_FILES[...]['tmp_name']` (or the routing request's uploaded file) --- never from request input --- so a crafted request cannot make `upload()` import an arbitrary readable file from the server. Under the command-line SAPIs (`cli`, `phpdbg`, `embed`) there is no HTTP upload to verify, so any path is accepted; this is how CLI import commands bring in local files, and the command author is responsible for the paths it passes. The check is made by `UploadedFileCheckerInterface` (default `UploadedFileChecker`), which you can replace if your runtime delivers uploads differently: bind the interface in an app module, or put a [Preference](/docs/packages/core/) on the class `UploadedFileChecker`.

`upload()` then derives the MIME type from the file's actual binary content using `finfo` (not the client-supplied value), then validates it against `allowed_mime_types`. It also cross-checks the file extension against `mime_extension_map` to ensure the extension matches the detected MIME type. The extension is lower-cased before it is compared and stored, so `PHOTO.JPG` is treated as `jpg`. Finally it checks `allowed_extensions`, writes the file to the configured `disk` (resolved through `FilesystemManager::disk()`) under a `YYYY/MM/<unique>.<ext>` path, and returns a persisted `Media` entity. All of these checks throw `UploadException` on failure. `retrieve()`, `exists()`, and `delete()` use the disk recorded on the entity, so media stored before a `disk` change is still found.

The `YYYY/MM` prefix comes from the injected PSR-20 [`ClockInterface`](/docs/packages/clock/), so a test that constructs `MediaManager` with a [`FakeClock`](/docs/packages/testing/#fakeclock) knows exactly where the file lands.

### Generating a Public URL

```php
use Marko\Media\Contracts\UrlGeneratorInterface;

class PostController
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {}

    public function show(
        int $id,
    ): void {
        $media = /* retrieve Media entity */;

        $url = $this->urlGenerator->url($media);
        // Returns: /storage/2025/06/abc123.jpg
    }
}
```

The URL is the `url` of the disk recorded on `Media::$disk` (from `config/filesystem.php`) + `/` + `media->path`, so it always points where the file was stored. `UrlGenerator` throws `UrlGenerationException` if that disk is not `'public' => true` or has no `url`. To serve media from a CDN, set the disk's `url` (e.g. `'url' => 'https://cdn.example.com'`).

### Attaching Media to an Entity

`AttachmentManager` provides a polymorphic join so any entity type can own media without schema changes:

```php title="app/blog/src/Service/PostService.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use App\Blog\Entity\Post;
use Marko\Media\Contracts\AttachmentInterface;
use Marko\Media\Entity\Media;

class PostService
{
    public function __construct(
        private AttachmentInterface $attachmentManager,
    ) {}

    public function addFeaturedImage(
        Post $post,
        Media $media,
    ): void {
        $this->attachmentManager->attach(
            $media,
            Post::class,
            $post->id,
        );
    }

    public function removeFeaturedImage(
        Post $post,
        Media $media,
    ): void {
        $this->attachmentManager->detach(
            $media,
            Post::class,
            $post->id,
        );
    }

    /** @return array<Media> */
    public function getImages(
        Post $post,
    ): array {
        return $this->attachmentManager->findByAttachable(
            Post::class,
            $post->id,
        );
    }
}
```

### Retrieving and Deleting Files

```php
use Marko\Media\Contracts\MediaManagerInterface;

// Get the raw file contents (throws FileNotFoundException if the file is gone from disk)
$contents = $this->mediaManager->retrieve($media);

// Check existence without fetching
$exists = $this->mediaManager->exists($media);

// Delete the file from disk and the Media record from the database
$this->mediaManager->delete($media);
```

### Image Processing

Install a driver package to enable resize, crop, and format conversion:

```bash
# GD extension (built into most PHP distributions)
composer require marko/media-gd

# Imagick extension (higher quality, more formats)
composer require marko/media-imagick
```

Once installed, the driver is automatically wired as the `ImageProcessorInterface` implementation:

```php title="app/blog/src/Service/ThumbnailService.php"
<?php

declare(strict_types=1);

namespace App\Blog\Service;

use Marko\Media\Contracts\ImageProcessorInterface;

class ThumbnailService
{
    public function __construct(
        private ImageProcessorInterface $imageProcessor,
    ) {}

    public function makeThumbnail(
        string $sourcePath,
    ): string {
        // Returns path to the resized image
        return $this->imageProcessor->resize(
            $sourcePath,
            300,
            300,
            true,
        );
    }

    public function convertToWebp(
        string $sourcePath,
    ): string {
        return $this->imageProcessor->convert(
            $sourcePath,
            'webp',
        );
    }
}
```

## Customization

### Custom Storage Backend

Switch to a different [filesystem](/docs/packages/filesystem/) disk (S3, or a disk with your own driver) by defining the disk in `config/filesystem.php` (with its driver package installed) and pointing `disk` in `config/media.php` at it. Give the disk `'public' => true` and a `url` so `UrlGenerator` can build links to it:

```php title="config/filesystem.php"
<?php

declare(strict_types=1);

return [
    'disks' => [
        's3' => [
            'driver' => 's3',
            'public' => true,
            'url'    => 'https://my-bucket.s3.amazonaws.com',
            // driver-specific keys...
        ],
    ],
];
```

```php title="config/media.php"
<?php

declare(strict_types=1);

return [
    'disk' => 's3',
    // ...
];
```

### Custom URL Generation

Override the URL format by replacing `UrlGenerator` via a [Preference](/docs/packages/core/):

```php title="app/web/src/Media/CdnUrlGenerator.php"
<?php

declare(strict_types=1);

namespace App\Web\Media;

use Marko\Core\Attributes\Preference;
use Marko\Media\Contracts\UrlGeneratorInterface;
use Marko\Media\Entity\Media;
use Marko\Media\Service\UrlGenerator;

#[Preference(replaces: UrlGenerator::class)]
readonly class CdnUrlGenerator extends UrlGenerator implements UrlGeneratorInterface
{
    public function url(
        Media $media,
    ): string {
        return 'https://cdn.example.com/' . $media->path;
    }
}
```

### Custom Image Processor

Implement `ImageProcessorInterface` and bind it in an app module instead of installing a driver package:

```php title="app/my-app/module.php"
<?php

declare(strict_types=1);

use App\Web\Media\VipsImageProcessor;
use Marko\Media\Contracts\ImageProcessorInterface;

return [
    'bindings' => [
        ImageProcessorInterface::class => VipsImageProcessor::class,
    ],
];
```

```php title="app/web/src/Media/VipsImageProcessor.php"
<?php

declare(strict_types=1);

namespace App\Web\Media;

use Marko\Media\Contracts\ImageProcessorInterface;

class VipsImageProcessor implements ImageProcessorInterface
{
    public function resize(
        string $imagePath,
        int $width,
        int $height,
        bool $maintainAspect = true,
    ): string {
        // libvips implementation
    }

    public function crop(
        string $imagePath,
        int $x,
        int $y,
        int $width,
        int $height,
    ): string {
        // libvips implementation
    }

    public function convert(
        string $imagePath,
        string $format,
    ): string {
        // libvips implementation
    }
}
```

## API Reference

### UploadedFile

```php
<?php

declare(strict_types=1);

namespace Marko\Media\Value;

readonly class UploadedFile
{
    public function __construct(
        public string $name,
        public string $tmpPath,
        public string $mimeType,
        public int $size,
        public string $extension,
    );
}
```

### MediaManagerInterface

```php
use Marko\Media\Contracts\MediaManagerInterface;
use Marko\Media\Entity\Media;
use Marko\Media\Value\UploadedFile;

// Validate, store, and persist a Media entity. Throws UploadException on failure.
public function upload(UploadedFile $file): Media;

// Read raw file contents from disk. Throws Marko\Media\Exceptions\FileNotFoundException when the stored file is gone.
public function retrieve(Media $media): string;

// Delete the file from disk and the Media record from the database.
public function delete(Media $media): void;

// Check whether the file exists on disk.
public function exists(Media $media): bool;
```

### UrlGeneratorInterface

```php
use Marko\Media\Contracts\UrlGeneratorInterface;
use Marko\Media\Entity\Media;

// Returns <disk url>/path for the given Media entity, using the disk recorded on Media::$disk.
// Throws UrlGenerationException when that disk is not public or has no url.
public function url(Media $media): string;
```

### AttachmentInterface

```php
use Marko\Media\Contracts\AttachmentInterface;
use Marko\Media\Entity\Media;

// Associate a Media entity with any entity type.
public function attach(
    Media $media,
    string $attachableType,
    int|string $attachableId,
): void;

// Dissociate a Media entity from an entity.
public function detach(
    Media $media,
    string $attachableType,
    int|string $attachableId,
): void;

// Return all Media entities attached to an entity.
/** @return array<Media> */
public function findByAttachable(
    string $attachableType,
    int|string $attachableId,
): array;
```

### MediaRepositoryInterface

```php
use Marko\Media\Contracts\MediaRepositoryInterface;
use Marko\Media\Entity\Media;

public function save(Media $media): Media;
public function delete(int $id): void;
public function find(int $id): ?Media;

/** @return array<Media> */
public function findMany(array $ids): array;
```

`findMany()` accepts an `array<int>` of IDs and returns all matching `Media` entities in a single query. Empty input returns an empty array without issuing a query. IDs with no matching row are silently skipped. The returned order is unspecified --- callers are responsible for reordering when a specific order is required.

The shipped `MediaRepository` is bound to this interface by default. Only an app that replaces it with its own implementation must implement this method.

### MediaAttachmentRepositoryInterface

The shipped `MediaAttachmentRepository` is bound to this interface by default. Replace it only if you store attachments yourself: bind the interface in an app module, or put a [Preference](/docs/packages/core/) on the class `MediaAttachmentRepository`.

```php
use Marko\Media\Contracts\MediaAttachmentRepositoryInterface;

public function attach(
    int $mediaId,
    string $attachableType,
    int|string $attachableId,
): void;
public function detach(
    int $mediaId,
    string $attachableType,
    int|string $attachableId,
): void;
/** @return array<int> */
public function findByAttachable(
    string $attachableType,
    int|string $attachableId,
): array;
```

### ImageProcessorInterface

```php
use Marko\Media\Contracts\ImageProcessorInterface;

// Resize an image, optionally preserving the aspect ratio.
public function resize(
    string $imagePath,
    int $width,
    int $height,
    bool $maintainAspect = true,
): string;

// Crop an image at the given coordinates.
public function crop(
    string $imagePath,
    int $x,
    int $y,
    int $width,
    int $height,
): string;

// Convert an image to a different format (e.g. 'webp', 'png').
public function convert(
    string $imagePath,
    string $format,
): string;
```

### ImageFormatSniffer

Detects a raster image's format from its magic bytes without decoding it. Image processor drivers call it before handing a file to a decoder, so the format allowlist is enforced on what the file actually is rather than on what the decoder decides after parsing it. Custom `ImageProcessorInterface` implementations should do the same.

```php
use Marko\Media\Image\ImageFormatSniffer;

// Returns JPEG, PNG, GIF, WEBP, AVIF, HEIC, TIFF or BMP (ImageMagick coder names).
// Throws ImageFormatException for anything else --- SVG, MVG, MSL, PostScript, PDF, etc.
public function sniff(string $path): string;

// Rejects empty paths, NUL bytes, ImageMagick coder prefixes ("msl:", "url:", "PNG:")
// and PHP stream wrappers ("phar://", "http://", "data:").
public function assertSafePath(string $path): void;
```

### MediaConfig

A [typed config object](/docs/packages/config/#typed-config-objects) for the `media.*` keys, marked `#[ConfigSection('media')]`. It is a `readonly` class with public properties:

| Property | Description |
|---|---|
| `string $disk` | `media.disk` |
| `int $maxFileSize` | `media.max_file_size` |
| `array $allowedMimeTypes` | `media.allowed_mime_types` |
| `array $allowedExtensions` | `media.allowed_extensions` |
| `array $mimeExtensionMap` | `media.mime_extension_map`, MIME type to its allowed extensions |

A missing key or a value of the wrong type stops the boot.

### UploadedFileCheckerInterface

```php
use Marko\Media\Contracts\UploadedFileCheckerInterface;

// True when tmpPath passes is_uploaded_file() under a web SAPI, or always under cli/phpdbg/embed.
public function isTrusted(string $tmpPath): bool;
```

The exception is a long-running HTTP runtime that serves requests under the `cli` SAPI, such as the RoadRunner worker. Once the runtime activates `Marko\Core\Upload\UploadedPathRegistry`, only the paths it registered for the current request are trusted. Plain CLI use is unchanged. A custom runtime does the same:

```php
use Marko\Core\Upload\UploadedPathRegistry;

$registry->activate();                      // once, when the runtime starts serving requests
$registry->register($uploadTempPath);       // for each upload temp file of the current request
$registry->isRegistered($uploadTempPath);   // what the checker asks
$registry->reset();                         // clears the paths between requests
```

`UploadedPathRegistry` must be the same shared instance the checker uses.

### Media Entity

```php
<?php

declare(strict_types=1);

namespace Marko\Media\Entity;

use Marko\Database\Entity\Entity;

class Media extends Entity
{
    public ?int $id;
    public string $filename;        // Storage filename (unique)
    public string $originalFilename; // Original uploaded name
    public string $mimeType;
    public int $size;               // Bytes
    public string $disk;            // Filesystem disk name
    public string $path;            // Relative path within disk (e.g. 2025/06/abc123.jpg)
    public ?string $metadata;       // JSON metadata, nullable
    public ?string $createdAt;
    public ?string $updatedAt;
}
```

### Exceptions

| Exception | Description |
|-----------|-------------|
| `MediaException` | Base exception for all media errors |
| `UploadException` | Thrown by `MediaManager::upload()` for validation failures --- `tmpPath` not received through PHP upload handling (web SAPI), file too large, MIME type not in `allowed_mime_types`, extension/MIME mismatch against `mime_extension_map`, invalid extension, or `finfo` unavailable |
| `UrlGenerationException` | Thrown by `UrlGenerator::url()` when the media's disk is not public or has no `url` configured |
| `FileNotFoundException` | Thrown by `MediaManager::retrieve()` when the stored file is gone from its disk. The filesystem exception is available through `getPrevious()` |
| `ImageFormatException` | Thrown by `ImageFormatSniffer` for unsafe paths (coder prefixes, stream wrappers), unreadable files, and content that is not a recognised raster image |

## Available Image Processing Drivers

- **marko/media-gd** --- Uses PHP's built-in GD extension, no additional system libraries required
- **marko/media-imagick** --- Uses the Imagick extension, supports more formats and higher quality transforms
