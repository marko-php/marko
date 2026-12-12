<?php

declare(strict_types=1);

use Marko\Clock\SystemClock;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Psr\Clock\ClockInterface;

return new PackageCase(
    use: function (Application $app): void {
        $clock = $app->container->get(ClockInterface::class);

        expect($clock)->toBeInstanceOf(SystemClock::class)
            ->and(abs($clock->now()->getTimestamp() - time()))->toBeLessThanOrEqual(5);
    },
);
