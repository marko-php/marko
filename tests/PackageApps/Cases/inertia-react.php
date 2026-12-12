<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Inertia\Frontend\InertiaFrontendInterface;
use Marko\Inertia\React\ReactInertiaFrontend;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['session-file'],
    env: ['VITE_USE_DEV_SERVER' => 'false'],
    files: [
        ...packageAppModule('PackageApps\\InertiaReact\\'),
        'public/build/.vite/manifest.json' => <<<'JSON'
            {
                "app/react-web/resources/js/app.jsx": {
                    "file": "assets/react-app.abc.js",
                    "isEntry": true,
                    "css": ["assets/react-app.def.css"]
                }
            }
            JSON,
        'app/package-app/src/ReportsController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\InertiaReact;

            use Marko\Inertia\Inertia;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class ReportsController
            {
                public function __construct(
                    private Inertia $inertia,
                ) {}

                #[Get('/reports')]
                public function index(
                    Request $request,
                ): Response {
                    return $this->inertia->render($request, 'Reports');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);

        $visit = $client->get('/reports');
        $frontend = $app->container->get(InertiaFrontendInterface::class);

        expect($frontend)->toBeInstanceOf(ReactInertiaFrontend::class)
            ->and($frontend->name())->toBe('react')
            ->and($visit->status())->toBe(200)
            ->and($visit->body())->toContain('<script type="module" src="/build/assets/react-app.abc.js"></script>')
            ->toContain('<link rel="stylesheet" href="/build/assets/react-app.def.css">')
            ->toContain('&quot;component&quot;:&quot;Reports&quot;')
            ->not->toContain('@react-refresh');
    },
);
