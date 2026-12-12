<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'not a module; Application uses it directly, so every case covers it',
);
