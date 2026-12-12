<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'SearchInterface cannot be resolved',
    issue: 923,
);
