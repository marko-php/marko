<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Marko\View\ViewInterface;
use Marko\Vite\Exceptions\ViteManifestException;
use Marko\Vite\Vite;

return new PackageCase(
    with: ['view-latte'],
    env: ['VITE_USE_DEV_SERVER' => 'false'],
    files: [
        ...packageAppModule('PackageApps\\Vite\\'),
        'app/package-app/resources/views/page.latte' => <<<'LATTE'
            {vite('resources/js/app.js')}
            {vite_preload('resources/fonts/body.woff2', 'font')}
            <img src="{vite_asset('resources/img/logo.svg')}">
            LATTE,
        'public/build/.vite/manifest.json' => <<<'JSON'
            {
                "resources/js/app.js": {
                    "file": "assets/app.123.js",
                    "src": "resources/js/app.js",
                    "isEntry": true,
                    "css": ["assets/app.456.css"],
                    "imports": ["_shared.789.js"]
                },
                "_shared.789.js": {
                    "file": "assets/shared.789.js",
                    "css": ["assets/shared.321.css"]
                },
                "resources/fonts/body.woff2": {
                    "file": "assets/body.654.woff2"
                },
                "resources/img/logo.svg": {
                    "file": "assets/logo.987.svg"
                }
            }
            JSON,
    ],
    use: function (Application $app): void {
        $vite = $app->container->get(Vite::class);

        expect($vite->useDevServer())->toBeFalse()
            ->and($vite->headTags('resources/js/app.js'))->toBe(implode("\n", [
                '<link rel="stylesheet" href="/build/assets/app.456.css">',
                '<link rel="stylesheet" href="/build/assets/shared.321.css">',
                '<script type="module" src="/build/assets/app.123.js"></script>',
                '<link rel="modulepreload" href="/build/assets/shared.789.js">',
            ]))
            ->and(fn () => $vite->headTags('resources/js/missing.js'))
            ->toThrow(ViteManifestException::class, 'resources/js/missing.js')
            ->and(
                $app->container->get(ViewInterface::class)->renderToString('package-app::page'),
            )->toBe(
                implode("\n", [
                    '<link rel="stylesheet" href="/build/assets/app.456.css">',
                    '<link rel="stylesheet" href="/build/assets/shared.321.css">',
                    '<script type="module" src="/build/assets/app.123.js"></script>',
                    '<link rel="modulepreload" href="/build/assets/shared.789.js">',
                    '<link rel="preload" href="/build/assets/body.654.woff2" as="font" crossorigin>',
                    '<img src="/build/assets/logo.987.svg">',
                ]),
            );
    },
);
