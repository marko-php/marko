# marko/process

Run external commands and capture their output--through an injected interface that a test can replace with a fake.

## Installation

```bash
composer require marko/process
```

## Quick Example

```php title="app/video/src/Service/ThumbnailMaker.php"
<?php

declare(strict_types=1);

namespace App\Video\Service;

use Marko\Process\ProcessRunnerInterface;
use Time\Duration;

class ThumbnailMaker
{
    public function __construct(
        private ProcessRunnerInterface $processRunner,
    ) {}

    public function make(
        string $video,
        string $image,
    ): void {
        $this->processRunner
            ->run(['ffmpeg', '-i', $video, '-frames:v', '1', $image], Duration::fromSeconds(30))
            ->throwIfFailed();
    }
}
```

## Documentation

Full usage, API reference, and examples: [marko/process](https://marko.build/docs/packages/process/)
