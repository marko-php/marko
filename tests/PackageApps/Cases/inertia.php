<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['session-file'],
    env: ['VITE_USE_DEV_SERVER' => 'false'],
    files: [
        ...packageAppModule('PackageApps\\Inertia\\'),
        'config/inertia.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'version' => 'v1',
                'asset_entry' => 'resources/js/app.js',
                'ssr' => ['enabled' => false, 'url' => 'http://localhost:13714'],
            ];
            PHP,
        'public/build/.vite/manifest.json' => <<<'JSON'
            {"resources/js/app.js": {"file": "assets/app.123.js", "isEntry": true}}
            JSON,
        'app/package-app/src/DashboardController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Inertia;

            use Marko\Inertia\Inertia;
            use Marko\Inertia\Middleware\InertiaMiddleware;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Middleware;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            #[Middleware(InertiaMiddleware::class)]
            readonly class DashboardController
            {
                public function __construct(
                    private Inertia $inertia,
                ) {}

                #[Get('/dashboard')]
                public function index(
                    Request $request,
                ): Response {
                    $this->inertia->share('appName', 'Marko');

                    return $this->inertia->render($request, 'Dashboard', [
                        'user' => ['name' => 'Paulo <b>'],
                        'stats' => fn (): array => ['orders' => 12],
                    ]);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);

        $visit = $client->get('/dashboard');
        $inertia = $client->get('/dashboard', headers: ['X-Inertia' => 'true']);

        preg_match('/<div id="app" data-page="([^"]+)"><\/div>/', $visit->body(), $matches);
        $page = json_decode(html_entity_decode($matches[1] ?? '{}', ENT_QUOTES), true);

        expect($visit->status())->toBe(200)
            ->and($visit->header('Content-Type'))->toContain('text/html')
            ->and($visit->body())->toContain('<script type="module" src="/build/assets/app.123.js"></script>')
            ->toContain('Paulo \u003Cb\u003E')
            ->not->toContain('Paulo <b>')
            ->and($page)->toBe([
                'component' => 'Dashboard',
                'props' => [
                    'errors' => [],
                    'flash' => [],
                    'appName' => 'Marko',
                    'user' => ['name' => 'Paulo <b>'],
                    'stats' => ['orders' => 12],
                ],
                'url' => '/dashboard',
                'version' => 'v1',
            ])
            ->and($inertia->status())->toBe(200)
            ->and($inertia->header('X-Inertia'))->toBe('true')
            ->and($inertia->header('Content-Type'))->toBe('application/json')
            ->and($inertia->body())->not->toContain('<html')
            ->and($inertia->json())->toBe($page);
    },
);
