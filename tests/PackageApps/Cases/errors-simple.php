<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Exceptions\MarkoException;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        // The deprecation is raised only when the script asks for it: the harness also boots this app
        // inside the test process, where it would fail the run
        ...packageAppModule(
            'PackageApps\\ErrorsSimple\\',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                if (defined('PACKAGE_APP_DEPRECATE_ON_BOOT')) {
                    trigger_error('Old module key used', E_USER_DEPRECATED);
                }

                return [];
                PHP,
        ),
        'scripts/deprecate-on-boot.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Application;

            require dirname(__DIR__) . '/vendor/autoload.php';

            define('PACKAGE_APP_DEPRECATE_ON_BOOT', true);

            // The production php.ini masks deprecations
            error_reporting(E_ALL);

            Application::boot(dirname(__DIR__));
            PHP,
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

        runPackageAppScript('scripts/deprecate.php');

        expect(file_get_contents('storage/deprecations.log'))
            ->toMatch('#^\[[^\]]+\] Old API used in scripts/deprecate\.php:\d+\n$#D');

        runPackageAppScript('scripts/deprecate-on-boot.php');

        expect(preg_match_all(
            '#^\[[^\]]+\] Old module key used in app/package-app/module\.php:\d+$#m',
            (string) file_get_contents('storage/deprecations.log'),
        ))->toBe(1);
    },
);
