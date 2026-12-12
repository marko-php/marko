<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'does not boot without marko/config, which it does not require',
    issue: 920,
);
