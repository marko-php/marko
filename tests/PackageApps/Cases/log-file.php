<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    use: function (Application $app): void {
        $app->container->get(LoggerInterface::class)->warning('Disk space low on {disk}', [
            'disk' => 'uploads',
            'free_mb' => 120,
        ]);

        $files = glob(getcwd() . '/storage/logs/*.log') ?: [];
        $written = $files === [] ? '' : (string) file_get_contents($files[0]);

        expect($files)->toHaveCount(1)
            ->and($written)->toContain('app.WARNING: Disk space low on uploads')
            ->toContain('"free_mb":120');
    },
);
