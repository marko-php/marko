<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'its only driver, translation-file, cannot be resolved',
    issue: 894,
);
