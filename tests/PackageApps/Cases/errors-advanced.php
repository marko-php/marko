<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule(
            'PackageApps\\ErrorsAdvanced\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\ErrorsSimple\Environment;

                // Render HTML on the command line, so the script prints a page
                return [
                    'arguments' => [
                        Environment::class => ['sapi' => 'fpm-fcgi'],
                    ],
                ];
                PHP,
        ),
        'scripts/boom.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Application;

            require dirname(__DIR__) . '/vendor/autoload.php';

            Application::boot(dirname(__DIR__));

            throw new RuntimeException('Gateway down');
            PHP,
        'scripts/deprecate.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Application;

            require dirname(__DIR__) . '/vendor/autoload.php';

            Application::boot(dirname(__DIR__));

            // The production php.ini masks deprecations
            error_reporting(E_ALL);

            foreach ([1, 2] as $attempt) {
                trigger_error('Old API used', E_USER_DEPRECATED);
            }
            PHP,
    ],
    use: function (Application $app): void {
        $hidden = runPackageAppScript('scripts/boom.php');
        $shown = withIntegrationAppEnv('local', fn (): array => runPackageAppScript('scripts/boom.php'));

        expect($app->container->get(ErrorHandlerInterface::class))->toBeInstanceOf(AdvancedErrorHandler::class)
            ->and($hidden['stdout'])->toContain('An error occurred')
            ->toContain('prefers-color-scheme: dark')
            ->not->toContain('Gateway down')
            ->and($shown['stdout'])->toContain('Gateway down')
            ->toContain('prefers-color-scheme: dark');

        runPackageAppScript('scripts/deprecate.php');

        expect(file_get_contents('storage/deprecations.log'))
            ->toMatch('#^\[[^\]]+\] Old API used in scripts/deprecate\.php:\d+\n$#D');
    },
);
