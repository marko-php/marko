<?php

declare(strict_types=1);

use Marko\Cache\Contracts\CacheInterface;
use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Time\Duration;

return new PackageCase(
    with: ['cache-file'],
    env: ['ENCRYPTION_KEY' => 'cGFja2FnZS1hcHAtY2FjaGUta2V5LTMyLWJ5dGVzISE='],
    use: function (Application $app): void {
        $cache = $app->container->get(CacheInterface::class);
        $computed = 0;
        $compute = function () use (&$computed): string {
            $computed++;

            return 'report ' . $computed;
        };

        $first = $cache->remember('report.daily', Duration::fromMinutes(5), $compute);
        $second = $cache->remember('report.daily', Duration::fromMinutes(5), $compute);

        $status = runIntegrationCommand($app, 'cache:status', ['--no-interaction']);

        expect($first)->toBe('report 1')
            ->and($second)->toBe('report 1')
            ->and($computed)->toBe(1)
            ->and($status['exitCode'])->toBe(0)
            ->and($status['output'])->toContain('Cache Driver: marko/cache-file')
            ->toContain('Items: 1');

        $cleared = runIntegrationCommand($app, 'cache:clear', ['--no-interaction']);
        $after = runIntegrationCommand($app, 'cache:status', ['--no-interaction']);
        $third = $cache->remember('report.daily', Duration::fromMinutes(5), $compute);

        expect($cleared['exitCode'])->toBe(0)
            ->and($cleared['output'])->toContain('Cache cleared successfully.')
            ->and($after['output'])->toContain('Items: 0')
            ->and($third)->toBe('report 2')
            ->and($computed)->toBe(2);
    },
);
