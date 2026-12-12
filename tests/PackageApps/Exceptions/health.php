<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'a check registered in a boot callback never runs',
    issue: 880,
);
