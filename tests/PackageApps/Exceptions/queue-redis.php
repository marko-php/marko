<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'a missing Redis server throws a raw Predis exception, not the documented one',
    issue: 978,
);
