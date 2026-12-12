<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Debugbar\Debugbar;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['database-sqlite', 'view-latte', 'log-file'],
    env: [
        'DEBUGBAR_ENABLED' => 'true',
        'DEBUGBAR_CAPTURE_CLI' => 'true',
    ],
    files: [
        ...packageAppModule('PackageApps\\Debugbar\\'),
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['driver' => 'sqlite', 'database' => 'storage/debugbar.sqlite'];
            PHP,
        'app/package-app/resources/views/dashboard.latte' => <<<'LATTE'
            <html><body><h1>Dashboard</h1></body></html>
            LATTE,
        'app/package-app/src/DashboardController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Debugbar;

            use Marko\Database\Connection\ConnectionInterface;
            use Marko\Log\Contracts\LoggerInterface;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use Marko\View\ViewInterface;

            readonly class DashboardController
            {
                public function __construct(
                    private ViewInterface $view,
                    private ConnectionInterface $connection,
                    private LoggerInterface $logger,
                ) {}

                #[Get('/dashboard')]
                public function index(): Response
                {
                    debugbar('Loaded dashboard');
                    $this->connection->query('SELECT 1 AS one');
                    $this->logger->info('Dashboard viewed');

                    return $this->view->render('package-app::dashboard');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        // Debugbar::boot() opened a buffer above the harness's own. Flushing it runs inject();
        // the harness buffer underneath then holds the finished page, and stays open.
        $response = $app->router->handle(integrationRequest('GET', '/dashboard'));

        expect($response->statusCode())->toBe(200);

        echo $response->body();
        ob_end_flush();
        $page = (string) ob_get_contents();

        $production = withIntegrationAppEnv(
            'production',
            fn (): string => $app->container->get(Debugbar::class)->inject('<html><body>plain</body></html>'),
        );

        expect($page)->toContain('<h1>Dashboard</h1>')
            ->and($page)->toContain('data-marko-debugbar')
            ->and($page)->toContain('<td class="marko-debugbar-level">info</td><td>')
            ->and($page)->toContain('Loaded dashboard</td>')
            ->and($page)->toContain('1 messages')
            ->and($page)->toContain('SELECT 1 AS one')
            ->and($page)->toContain('Dashboard viewed')
            ->and($page)->toContain('package-app::dashboard')
            ->and(strripos($page, '</body>'))->toBeGreaterThan(strripos($page, 'data-marko-debugbar'))
            ->and($production)->toBe('<html><body>plain</body></html>');
    },
);
