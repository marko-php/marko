# marko/media

Manage file uploads and media — handles validation, storage via any filesystem driver, URL generation, and polymorphic entity attachments.

## Installation

```bash
composer require marko/media
```

## Quick Example

```php title="app/blog/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Blog\Controller;

use Marko\Media\Contracts\MediaManagerInterface;
use Marko\Media\Value\UploadedFile;

class PostController
{
    public function __construct(
        private MediaManagerInterface $mediaManager,
    ) {}

    public function uploadAvatar(): void
    {
        $file = new UploadedFile(
            $_FILES['avatar']['name'],
            $_FILES['avatar']['tmp_name'],
            $_FILES['avatar']['type'],
            $_FILES['avatar']['size'],
            pathinfo($_FILES['avatar']['name'], PATHINFO_EXTENSION),
        );

        $media = $this->mediaManager->upload($file);
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/media](https://marko.build/docs/packages/media/)
