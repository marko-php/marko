# marko/filesystem-local

Local filesystem driver--reads and writes files on disk with path traversal protection, atomic writes and ranged reads, plus signed URLs and direct uploads when configured.

## Installation

```bash
composer require marko/filesystem-local
```

This automatically installs `marko/filesystem`, `marko/routing` and `marko/config`. Requires the `ext-fileinfo` PHP extension.

## Quick Example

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
}
```

## Documentation

Full usage, API reference, and examples: [marko/filesystem-local](https://marko.build/docs/packages/filesystem-local/)
