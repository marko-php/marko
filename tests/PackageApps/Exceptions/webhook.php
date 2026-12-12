<?php

declare(strict_types=1);

use Marko\Tests\PackageApps\PackageException;

return new PackageException(
    reason: 'a queued webhook is never sent',
    issue: 938,
);
