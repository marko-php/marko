<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Routing\Http\Request;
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
        'app/package-app/src/CheckoutController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Log;

            use Marko\Routing\Attributes\Get;
            use RuntimeException;

            class CheckoutController
            {
                #[Get('/checkout')]
                public function checkout(): never
                {
                    throw new RuntimeException('Checkout broke');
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

        expect(fn () => $app->router->handle(new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/checkout',
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_HOST' => 'shop.example',
        ])))->toThrow(RuntimeException::class, 'Checkout broke');

        $records = array_filter(
            file($files[0], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
            static fn (string $line): bool => str_contains($line, '"message":"Checkout broke"'),
        );

        expect($records)->toHaveCount(1)
            ->and(array_first($records))->toContain('app.ERROR: RuntimeException: Checkout broke');
    },
);
