<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    env: ['LOG_HANDLERS' => 'stream'],
    files: [
        'scripts/log.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Core\Application;
            use Marko\Log\Contracts\LoggerInterface;

            require dirname(__DIR__) . '/vendor/autoload.php';

            $app = Application::boot(dirname(__DIR__));

            $app->container->get(LoggerInterface::class)->error('Payment failed for order {order_id}', ['order_id' => 7]);
            PHP,
    ],
    use: function (Application $app): void {
        // STDERR of the test process cannot be read, so a script of the project logs in a process of its own
        $result = runPackageAppScript('scripts/log.php');

        expect($result['exitCode'])->toBe(0, $result['stderr'])
            ->and($result['stderr'])->toContain('app.ERROR: Payment failed for order 7 {"order_id":7}')
            ->and($result['stdout'])->toBe('');
    },
);
