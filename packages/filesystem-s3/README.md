# marko/filesystem-s3

S3 filesystem driver — stores files in Amazon S3 or any S3-compatible service with URL generation, pre-signed URLs, direct uploads and ranged reads.

## Installation

```bash
composer require marko/filesystem-s3
```

This automatically installs `marko/filesystem` and `aws/aws-sdk-php`.

## Quick Example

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
        $this->filesystemManager->disk('s3')->write($path, $contents);
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/filesystem-s3](https://marko.build/docs/packages/filesystem-s3/)
