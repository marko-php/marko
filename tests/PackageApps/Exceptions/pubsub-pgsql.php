<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'a missing server ends in an event loop error',
    issue: 979,
);
