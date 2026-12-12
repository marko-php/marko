<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'the loader cannot be resolved',
    issue: 894,
);
