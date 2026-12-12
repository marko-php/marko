<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use Marko\Vite\Exceptions\ViteManifestException;
use Marko\Vite\Vite;

return new PackageCase(
    env: ['VITE_USE_DEV_SERVER' => 'false'],
    files: [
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
            ->toThrow(ViteManifestException::class, 'resources/js/missing.js');
    },
);
