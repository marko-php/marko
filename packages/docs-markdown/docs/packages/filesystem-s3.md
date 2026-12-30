---
title: marko/filesystem-s3
description: S3 filesystem driver — stores files in Amazon S3 or any S3-compatible service with URL generation and pre-signed URLs.
---

S3 filesystem driver --- stores files in Amazon S3 or any S3-compatible service with URL generation and pre-signed URLs. Supports key prefixing, visibility via ACLs, MIME type detection, public URL generation, and temporary pre-signed URLs for private files. Works with Amazon S3, MinIO, DigitalOcean Spaces, Cloudflare R2, and any S3-compatible service. Uses the AWS SDK for PHP.

Implements `FilesystemInterface`, `RangedReadInterface`, `TemporaryUrlInterface` and `DirectUploadInterface` from [`marko/filesystem`](/docs/packages/filesystem/).

## Installation

```bash
composer require marko/filesystem-s3
```

This automatically installs `marko/filesystem` and `aws/aws-sdk-php`.

## Configuration

Add an S3 disk to your filesystem config:

```php title="config/filesystem.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'default' => 'local',
    'disks' => [
        's3' => [
            'driver' => 's3',
            'bucket' => Env::string('AWS_BUCKET', ''),
            'region' => Env::string('AWS_DEFAULT_REGION', ''),
            'key' => Env::string('AWS_ACCESS_KEY_ID', ''),
            'secret' => Env::string('AWS_SECRET_ACCESS_KEY', ''),
            'prefix' => '',
        ],
    ],
];
```

For S3-compatible services, add endpoint configuration:

```php title="config/filesystem.php"
's3' => [
    'driver' => 's3',
    'bucket' => Env::string('S3_BUCKET', ''),
    'region' => Env::string('S3_REGION', ''),
    'key' => Env::string('S3_KEY', ''),
    'secret' => Env::string('S3_SECRET', ''),
    'endpoint' => Env::string('S3_ENDPOINT', ''),
    'path_style_endpoint' => true,
],
```

### S3Config

The factory builds an `S3Config` value object from your disk configuration. The following keys are supported:

| Key | Required | Default | Description |
|---|---|---|---|
| `bucket` | Yes | --- | S3 bucket name |
| `region` | Yes | --- | AWS region (e.g., `us-east-1`) |
| `key` | Yes | --- | AWS access key ID |
| `secret` | Yes | --- | AWS secret access key |
| `prefix` | No | `''` | Key prefix applied to all paths |
| `endpoint` | No | `null` | Custom endpoint URL for S3-compatible services |
| `url` | No | `null` | Custom base URL for public URL generation |
| `path_style_endpoint` | No | `false` | Use path-style URLs instead of virtual-hosted |

## Usage

Use `FilesystemManagerInterface` to access the S3 disk:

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
        $this->filesystemManager->disk('s3')->write(
            $path,
            $contents,
            ['visibility' => 'public'],
        );
    }

    public function download(
        string $path,
    ): string {
        return $this->filesystemManager->disk('s3')->read($path);
    }
}
```

### URL Generation

The S3 disk gives you public URLs and temporary pre-signed URLs:

```php
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;
use Time\Duration;

/** @var S3Filesystem $s3 */
$s3 = $this->filesystemManager->disk('s3');

// Public URL
$url = $s3->url('images/photo.jpg');

// Temporary pre-signed URL, through the capability (no check of the disk class)
$tempUrl = $this->filesystemManager
    ->capability(TemporaryUrlInterface::class, 's3')
    ->temporaryUrl('private/report.pdf', Duration::fromHours(1));
```

`temporaryUrl()` is the `TemporaryUrlInterface` contract. Code that must work on any disk asks `capability()` for it. Only `url()` is specific to S3. When you call `temporaryUrl()` on an `S3Filesystem` yourself, `expiration` may be `null`, which means one hour.

The expiration is a `Time\Duration`. It must be between 1 second and 7 days (the SigV4 maximum); a fraction of a second rounds up. Any other value throws a `FilesystemException` rather than producing a URL that S3 would reject or that never expires as intended. The URL is a credential: do not log it.

Public URLs are constructed based on your configuration:

- **Custom `url`** --- uses the configured base URL directly.
- **Custom `endpoint` with path-style** --- uses the endpoint with the bucket in the path.
- **Default** --- uses the standard S3 virtual-hosted URL format: `https://{bucket}.s3.{region}.amazonaws.com/{key}`.

### Ranged Reads

`readRange()` sends an HTTP `Range` request, so only the bytes you ask for cross the network:

```php
use Marko\Filesystem\Contracts\RangedReadInterface;

$ranged = $this->filesystemManager->capability(RangedReadInterface::class, 's3');

foreach ($ranged->readRange('videos/intro.mp4', offset: 0, length: 1_048_576) as $chunk) {
    echo $chunk;
}
```

The request runs when you call `readRange()`. Reading the chunks is lazy. With the SDK's default handler and `allow_url_fopen` on, the answer is streamed from the connection. Without `allow_url_fopen`, the HTTP client falls back to cURL, and the range is buffered in `php://temp` before it is read. The bytes are the same, but the first chunk arrives only when the whole range has.

A missing object throws `FileNotFoundException`. An offset at or past the end of the object, a negative offset or a length below 1 throws `FileRangeException`. The S3 driver needs `s3:GetObject`, as `read()` does.

### Direct Uploads

A browser can send a large file to your bucket in parts, without the file passing through PHP. This is S3's multipart upload. The flow, the `UploadSession` and the JavaScript are on the [`marko/filesystem`](/docs/packages/filesystem/#direct-uploads) page. This section covers what is specific to S3.

```php
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Time\Duration;

$uploads = $this->filesystemManager->capability(DirectUploadInterface::class, 's3');

$session = $uploads->beginUpload('videos/clip.mp4', size: 52_428_800, partSize: 8_388_608);
$url = $uploads->partUrl($session, partNumber: 1, expiration: Duration::fromHours(1));

// The browser sends every part with PUT, then:
$info = $uploads->completeUpload($session);
```

The limits are S3's:

| Limit | Value |
|---|---|
| Smallest part (every part but the last) | 5 MiB. A single part may be smaller |
| Largest part | 5 GiB |
| Most parts | 10 000 |

`beginUpload()` checks them and throws `UploadException` with the limit and a suggested part size. The part size also decides the layout: a 50 MiB file in 8 MiB parts is 7 parts, the last one 2 MiB. A one-part upload is a normal `beginUpload()` with `partSize` equal to the size.

**The size is checked at completion, not by the URL.** A pre-signed `UploadPart` URL cannot fix the length of the part: the AWS SDK never signs `Content-Length`. So a browser can send a different number of bytes than you planned. `completeUpload()` calls `ListParts`, compares every part with the session, and throws `UploadException` for a missing part or a part of the wrong length. It then joins the parts and reads the file's information. If that last read fails, the file is stored and `completeUpload()` throws `UploadStoredException`: do not complete again, read the file with `info()`. A refused completion leaves the upload open. Send the part again and complete again, or call `abortUpload()`. Bytes that were sent and never completed still cost storage until the upload is aborted.

The file gets the content type of its extension, as `write()` does. The browser cannot choose it.

`abortUpload()` drops the upload and its parts. Aborting an upload that S3 no longer knows is not an error.

#### CORS

The browser sends the parts to the bucket from your page, so the bucket needs a CORS rule that allows `PUT` from your origin:

```json
[
  {
    "AllowedOrigins": ["https://app.example.com"],
    "AllowedMethods": ["PUT"],
    "AllowedHeaders": ["*"],
    "MaxAgeSeconds": 3000
  }
]
```

Part requests are sent with `credentials: 'omit'`, so the rule needs no `AllowCredentials` and no wildcard-origin workaround.

#### Permissions

The credentials in the disk config need:

- `s3:PutObject` to begin an upload, to send parts (a part URL is signed with it) and to complete it
- `s3:ListMultipartUploadParts` to check the parts at completion
- `s3:GetObject` to read the file's information after completion (`HeadObject`). Without it the file is stored, but `completeUpload()` throws `UploadStoredException`
- `s3:AbortMultipartUpload` to abort

#### Unfinished uploads

S3 keeps the parts of an upload that is never completed or aborted, and bills for them. Add a lifecycle rule to the bucket that aborts old uploads:

```json
{
  "Rules": [
    {
      "ID": "abort-unfinished-uploads",
      "Status": "Enabled",
      "Filter": {"Prefix": ""},
      "AbortIncompleteMultipartUpload": {"DaysAfterInitiation": 7}
    }
  ]
}
```

The driver does not clean up for you on S3.

### Key Prefixing

All keys are automatically prefixed when a `prefix` is configured, keeping your S3 bucket organized without changing application paths:

```php
// With prefix 'uploads':
// Application path: 'images/photo.jpg'
// S3 key: 'uploads/images/photo.jpg'
```

Paths follow the shared [path rules](/docs/packages/filesystem/#path-rules): a leading `/`, empty and `.` segments are dropped, so `/images/photo.jpg` and `images//./photo.jpg` map to the same key. A trailing `/` is kept, since `dir/` is the directory marker object. To keep every operation inside the prefix---including on S3-compatible gateways and proxies that resolve dot-segments---paths are validated before any request is made:

- A `..` segment (e.g. `../other-tenant/file.txt`) throws `PathException::traversalAttempt()`.
- A NUL byte or a backslash throws `PathException::invalidPath()`.
- `deleteDirectory()` on the disk root (`''`, `/`, `.`) throws `PathException::rootDeletion()` instead of deleting everything under the prefix.

`..` inside a name (e.g. `notes..txt`) is allowed. When copying, the source key is URL-encoded per segment, so characters such as `?`, `#`, `+` and spaces are treated as part of the key.

### Visibility

Visibility is managed via S3 ACLs. Pass `'visibility'` in the options array when writing, or use `setVisibility()` to change it after the fact:

```php
use Marko\Filesystem\S3\Filesystem\S3Filesystem;

/** @var S3Filesystem $s3 */
$s3 = $this->filesystemManager->disk('s3');

// Write with public visibility
$s3->write('images/photo.jpg', $contents, ['visibility' => 'public']);

// Change visibility later
$s3->setVisibility('images/photo.jpg', 'private');

// Check current visibility
$visibility = $s3->visibility('images/photo.jpg'); // 'public' or 'private'
```

`info()` also reports the real visibility. It makes two requests, `HeadObject` and `GetObjectAcl`, and needs the `s3:GetObjectAcl` permission. `size()`, `lastModified()` and `mimeType()` make one request and do not need it.

On a service without ACL support, such as Cloudflare R2, `info()->visibility` is `null` (not known), while `visibility()` throws.

## Customization

Replace the S3 filesystem with a Preference for custom behavior:

```php title="app/files/src/Filesystem/CdnS3Filesystem.php"
<?php

declare(strict_types=1);

namespace App\Files\Filesystem;

use Marko\Core\Attributes\Preference;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;

#[Preference(replaces: S3Filesystem::class)]
readonly class CdnS3Filesystem extends S3Filesystem
{
    public function url(
        string $path,
    ): string {
        // Return CDN URL instead of direct S3 URL
        return 'https://cdn.example.com/' . ltrim($path, '/');
    }
}
```

The replacement applies to every disk that uses the `s3` driver. A replacement with its own constructor must keep the parameters the factory passes, `$client` and `$config`, or building the disk throws an `ArgumentException`. Other parameters are autowired.

`readRange()` asks S3 for the range itself and does not call `readStream()`. A Preference or plugin that changes what `readStream()` returns, for example to decrypt it, must cover `readRange()` too. Otherwise an HTTP range request gets the stored bytes. This override takes ranges from `readStream()`, at the cost of fetching the whole object:

```php title="app/files/src/Filesystem/DecryptingS3Filesystem.php"
<?php

declare(strict_types=1);

namespace App\Files\Filesystem;

use Marko\Core\Attributes\Preference;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;
use Marko\Routing\File\ResourceChunkReader;

#[Preference(replaces: S3Filesystem::class)]
readonly class DecryptingS3Filesystem extends S3Filesystem
{
    // readStream() decrypts

    public function readRange(
        string $path,
        int $offset,
        ?int $length = null,
    ): iterable {
        return new ResourceChunkReader()->read($this->readStream($path), $offset, $length);
    }
}
```

`ResourceChunkReader` is in [`marko/routing`](/docs/packages/routing/). A plugin must target `S3Filesystem` and hook both methods, because `FilesystemInterface` has no `readRange()`.

## API Reference

Implements all methods from `FilesystemInterface`. See [`marko/filesystem`](/docs/packages/filesystem/) for the full contract.

### S3-Specific Methods

| Method | Description |
|---|---|
| `url(string $path): string` | Generate a public URL for the given path |
| `temporaryUrl(string $path, ?Duration $expiration = null): string` | Generate a temporary pre-signed URL (default: 1 hour; 1 second to 7 days). Also the `TemporaryUrlInterface` method |

### Capability Methods

| Method | Description |
|---|---|
| `readRange(string $path, int $offset, ?int $length = null): iterable` | Read a byte range with an HTTP `Range` request (`RangedReadInterface`) |
| `beginUpload(string $path, int $size, int $partSize): UploadSession` | Start a multipart upload and check S3's limits (`DirectUploadInterface`) |
| `partUrl(UploadSession $session, int $partNumber, Duration $expiration): string` | Pre-signed `PUT` URL for one part, 1 second to 7 days |
| `completeUpload(UploadSession $session): FileInfo` | List the parts, check them against the session, and join them. A refusal leaves the upload open |
| `abortUpload(UploadSession $session): void` | Drop the upload and its parts |

### FilesystemInterface Methods

| Method | Description |
|---|---|
| `exists(string $path): bool` | Check if a file exists |
| `isFile(string $path): bool` | Check if the path is a file |
| `isDirectory(string $path): bool` | Check if the path is a directory |
| `info(string $path): FileInfo` | Get file metadata (size, last modified, MIME type, visibility). Makes two requests and needs `s3:GetObjectAcl` |
| `read(string $path): string` | Read file contents as a string |
| `readStream(string $path): mixed` | Read the whole object as a stream resource. Use `readRange()` to read part of it |
| `write(string $path, string $contents, array $options = []): bool` | Write contents to a file |
| `writeStream(string $path, mixed $resource, array $options = []): bool` | Write a stream resource to a file |
| `append(string $path, string $contents): bool` | Append contents to a file (reads + rewrites in S3) |
| `delete(string $path): bool` | Delete a file |
| `copy(string $source, string $destination): bool` | Copy a file |
| `move(string $source, string $destination): bool` | Move a file (copy + delete) |
| `size(string $path): int` | Get the file size in bytes |
| `lastModified(string $path): int` | Get the last modified timestamp |
| `mimeType(string $path): string` | Get the MIME type |
| `listDirectory(string $path = '/'): DirectoryListingInterface` | List files and directories. Paginates automatically via S3 continuation tokens, so directories with more than 1 000 objects are fully enumerated. |
| `makeDirectory(string $path): bool` | Create a directory marker |
| `deleteDirectory(string $path): bool` | Delete a directory and all its contents. Paginates via continuation tokens to handle directories with more than 1 000 objects; throws `FilesystemException` loudly if any individual delete fails. |
| `setVisibility(string $path, string $visibility): bool` | Set file visibility via ACL (`public` or `private`) |
| `visibility(string $path): string` | Get the current visibility (`public` or `private`) |

### MIME Type Detection

The driver automatically detects MIME types from file extensions when writing. Over 40 common types are supported, including images, documents, audio, video, fonts, and archives. Unrecognized extensions default to `application/octet-stream`. You can override detection by passing `content_type` in the options array:

```php
$s3->write('data.bin', $contents, ['content_type' => 'application/custom']);
```
