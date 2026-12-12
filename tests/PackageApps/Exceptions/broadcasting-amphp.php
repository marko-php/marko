<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: "a missing Redis server throws an Amp exception after 6 seconds, not the package's own",
    issue: 979,
);
