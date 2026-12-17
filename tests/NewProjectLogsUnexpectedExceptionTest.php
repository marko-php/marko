<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Routing\Http\Request;

require_once __DIR__ . '/Support/app-project.php';

/**
 * The marko packages a new project installs: what the skeleton and the framework require, with
 * the packages those require in turn (`require` only, never `require-dev`).
 *
 * @return list<string> Package folder names under packages/
 */
function newProjectPackages(): array
{
    $packages = dirname(__DIR__) . '/packages';
    $pending = ['skeleton', 'framework'];
    $installed = [];

    while ($pending !== []) {
        $name = array_shift($pending);
        $composer = json_decode(
            (string) file_get_contents("$packages/$name/composer.json"),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach (array_keys($composer['require'] ?? []) as $required) {
            $package = str_starts_with($required, 'marko/') ? substr($required, strlen('marko/')) : null;

            if (
                $package !== null
                && !in_array($package, $installed, true)
                && !in_array($package, $pending, true)
            ) {
                $pending[] = $package;
            }
        }

        if ($name !== 'skeleton') {
            $installed[] = $name;
        }
    }

    return $installed;
}

it('logs an unexpected exception in a new project', function (): void {
    $saved = [];

    foreach (
        [
            'APP_ENV',
            'MARKO_ENV',
            'DISCOVERY_CACHE_ENABLED',
            'DISCOVERY_CACHE_PATH',
            'LOG_HANDLERS',
            'LOG_FORMATTER',
            'LOG_PATH',
            'LOG_LEVEL',
            'LOG_CHANNEL',
            'LOG_MAX_FILES',
            'LOG_MAX_FILE_SIZE',
            'LOG_UNHANDLED_EXCEPTIONS',
        ] as $key
    ) {
        $saved[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    $message = 'unexpected-' . bin2hex(random_bytes(8));
    $project = createIntegrationProject(newProjectPackages());
    $app = null;

    try {
        makeIntegrationDirectory("$project/app/shop/src");
        file_put_contents("$project/app/shop/composer.json", json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ['NewProjectShop\\' => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents("$project/app/shop/src/ShopController.php", <<<PHP
            <?php

            declare(strict_types=1);

            namespace NewProjectShop;

            use Marko\\Routing\\Attributes\\Get;
            use RuntimeException;

            class ShopController
            {
                #[Get('/boom')]
                public function boom(): never
                {
                    throw new RuntimeException('$message');
                }
            }
            PHP);

        $app = Application::boot($project);

        expect(fn () => $app->router->handle(new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/boom',
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_HOST' => 'shop.example',
        ])))->toThrow(RuntimeException::class, $message);

        $lines = [];

        foreach (glob("$project/storage/logs/*.log") ?: [] as $file) {
            array_push($lines, ...file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        }

        $records = array_values(array_filter(
            $lines,
            static fn (string $line): bool => str_contains($line, '"message":"' . $message . '"'),
        ));

        expect($records)->toHaveCount(1)
            ->and($records[0])->toContain('app.ERROR: RuntimeException: ' . $message);
    } finally {
        $app?->shutdown();
        removeIntegrationProject($project);

        foreach ($saved as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    }
});
