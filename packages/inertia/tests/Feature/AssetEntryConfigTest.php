<?php

declare(strict_types=1);

namespace Marko\Inertia\Tests\Feature\AssetEntryConfig;

use Marko\Core\Application;
use Marko\Inertia\Exceptions\InertiaConfigurationException;
use Marko\Inertia\Inertia;
use Marko\Routing\Http\Request;
use Marko\Session\Contracts\SessionInterface;
use Marko\Testing\Fake\FakeSession;

const ASSET_ENTRY_PACKAGES = [
    'clock',
    'config',
    'core',
    'inertia',
    'routing',
    'session',
    'session-file',
    'validation',
    'vite',
];

const ASSET_ENTRY_ENV_KEYS = [
    'APP_ENV',
    'MARKO_ENV',
    'VITE_ENTRY',
    'VITE_DEV_SERVER_URL',
    'VITE_USE_DEV_SERVER',
    'INERTIA_REACT_CLIENT_ENTRY',
    'INERTIA_SVELTE_CLIENT_ENTRY',
    'INERTIA_VUE_CLIENT_ENTRY',
    'INERTIA_SSR_ENABLED',
    'INERTIA_SSR_URL',
    'DISCOVERY_CACHE_ENABLED',
    'DISCOVERY_CACHE_PATH',
];

/**
 * Boot a temporary project with the real module.php files and shipped config of the given frontend package,
 * and render the Home page.
 *
 * @param array<string, mixed>|null $inertiaConfig The project's config/inertia.php, or null for none
 */
function renderAssetEntryApp(
    object $test,
    string $frontend,
    ?array $inertiaConfig,
): string {
    $project = createIntegrationProject([...ASSET_ENTRY_PACKAGES, $frontend]);
    $test->project = $project;

    if ($inertiaConfig !== null) {
        makeIntegrationDirectory("$project/config");
        file_put_contents("$project/config/inertia.php", '<?php return ' . var_export($inertiaConfig, true) . ';');
    }

    $test->app = Application::boot($project);
    $test->app->container->instance(SessionInterface::class, new FakeSession());

    return $test->app->container->get(Inertia::class)->render(new Request(), 'Home')->body();
}

beforeEach(function (): void {
    $this->app = null;
    $this->project = null;
    $this->savedEnv = [];

    foreach (ASSET_ENTRY_ENV_KEYS as $key) {
        $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    foreach ([
        'APP_ENV' => 'local',
        'VITE_DEV_SERVER_URL' => 'http://localhost:5173',
    ] as $key => $value) {
        $_ENV[$key] = $value;
        putenv("$key=$value");
    }
});

afterEach(function (): void {
    $this->app?->shutdown();

    if ($this->project !== null) {
        removeIntegrationProject($this->project);
    }

    foreach ($this->savedEnv as $key => [$env, $process]) {
        unset($_ENV[$key]);
        putenv($key);

        if ($env !== null) {
            $_ENV[$key] = $env;
        }

        if ($process !== false) {
            putenv("$key=$process");
        }
    }
});

it('loads the asset_entry of the app config instead of the frontend package default', function (): void {
    $body = renderAssetEntryApp($this, 'inertia-vue', ['asset_entry' => 'mine.js']);

    expect($body)
        ->toContain('src="http://localhost:5173/mine.js"')
        ->not->toContain('app/vue-web/resources/js/app.js');
});

it('rejects assetEntry in the config of a booted app', function (): void {
    expect(fn () => renderAssetEntryApp($this, 'inertia-vue', ['assetEntry' => 'mine.js']))
        ->toThrow(InertiaConfigurationException::class, '"inertia.assetEntry" is now "inertia.asset_entry"');
});

it('loads the default entry of each frontend package', function (string $frontend, string $entry): void {
    $body = renderAssetEntryApp($this, $frontend, null);

    expect($body)->toContain("src=\"http://localhost:5173/$entry\"");
})->with([
    'react' => ['inertia-react', 'app/react-web/resources/js/app.jsx'],
    'svelte' => ['inertia-svelte', 'app/svelte-web/resources/js/app.js'],
    'vue' => ['inertia-vue', 'app/vue-web/resources/js/app.js'],
]);
