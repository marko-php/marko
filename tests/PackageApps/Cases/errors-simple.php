<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Exceptions\MarkoException;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        'scripts/boom.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Application;
            use Marko\Core\Exceptions\MarkoException;

            require dirname(__DIR__) . '/vendor/autoload.php';

            Application::boot(dirname(__DIR__));

            throw new MarkoException(
                message: 'Gateway down',
                context: 'Charging order 7',
                suggestion: 'Check GATEWAY_KEY',
            );
            PHP,
    ],
    use: function (Application $app): void {
        $hidden = runPackageAppScript('scripts/boom.php');
        $shown = withIntegrationAppEnv('local', fn (): array => runPackageAppScript('scripts/boom.php'));

        expect($hidden['stdout'])->toContain('An error occurred')
            ->toContain('Error ID: ')
            ->not->toContain(MarkoException::class)
            ->not->toContain('Charging order 7')
            ->not->toContain('Check GATEWAY_KEY')
            ->not->toContain('boom.php')
            ->and($shown['stdout'])->toContain(MarkoException::class)
            ->toContain('Gateway down')
            ->toContain('Context: Charging order 7')
            ->toContain('Suggestion: Check GATEWAY_KEY')
            ->toContain('boom.php');
    },
);
