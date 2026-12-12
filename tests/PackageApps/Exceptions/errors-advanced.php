<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'does not boot: it and errors-simple bind the same interface',
    issue: 879,
);
