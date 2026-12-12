<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Log\OrderService;

return new PackageCase(
    with: ['log-file'],
    env: ['LOG_LEVEL' => 'warning'],
    files: [
        ...packageAppModule('PackageApps\\Log\\'),
        'app/package-app/src/OrderService.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Log;

            use Marko\Log\Contracts\LoggerInterface;

            readonly class OrderService
            {
                public function __construct(
                    private LoggerInterface $logger,
                ) {}

                public function place(
                    int $orderId,
                ): void {
                    $this->logger->info('Order placed', ['order_id' => $orderId]);
                    $this->logger->error('Payment failed for order {order_id}', ['order_id' => $orderId]);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $app->container->get(OrderService::class)->place(7);

        $files = glob(getcwd() . '/storage/logs/*.log') ?: [];
        $written = $files === [] ? '' : (string) file_get_contents($files[0]);

        expect($files)->toHaveCount(1)
            ->and($written)->toContain('app.ERROR: Payment failed for order 7 {"order_id":7}')
            ->not->toContain('Order placed')
            ->not->toContain('app.INFO');
    },
);
