<?php

declare(strict_types=1);

use Marko\Config\Exceptions\ConfigException;
use Marko\Core\Application;
use Marko\Vite\Exceptions\ViteConfigurationException;
use Marko\Vite\Vite;

const VITE_CONFIG_FILE = __DIR__ . '/../config/vite.php';
const VITE_CONFIG_VARIABLES = [
    'VITE_USE_DEV_SERVER',
    'MARKO_ENV',
    'APP_ENV',
    'VITE_DEV_SERVER_URL',
    'VITE_ENTRY',
    'DISCOVERY_CACHE_ENABLED',
    'DISCOVERY_CACHE_PATH',
];

beforeEach(function (): void {
    $this->originalEnv = [];
    $this->app = null;
    $this->project = null;

    foreach (VITE_CONFIG_VARIABLES as $variable) {
        $this->originalEnv[$variable] = [$_ENV[$variable] ?? null, getenv($variable)];
        unset($_ENV[$variable]);
        putenv($variable);
    }
});

afterEach(function (): void {
    $this->app?->shutdown();

    if ($this->project !== null) {
        removeIntegrationProject($this->project);
    }

    foreach ($this->originalEnv as $variable => [$env, $process]) {
        unset($_ENV[$variable]);
        putenv($variable);

        if ($env !== null) {
            $_ENV[$variable] = $env;
        }

        if ($process !== false) {
            putenv("$variable=$process");
        }
    }
});

it('reads the manifest when no environment is set', function (): void {
    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeFalse();
});

it('follows MARKO_ENV before APP_ENV', function (): void {
    $_ENV['MARKO_ENV'] = 'production';
    $_ENV['APP_ENV'] = 'local';

    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeFalse();

    $_ENV['MARKO_ENV'] = 'local';
    unset($_ENV['APP_ENV']);

    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeTrue();

    $_ENV['APP_ENV'] = 'production';

    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeTrue();
});

it('uses the dev server for development, dev and local', function (): void {
    foreach (['development', 'dev', 'local'] as $environment) {
        $_ENV['APP_ENV'] = $environment;

        expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeTrue($environment);
    }
});

it('lets VITE_USE_DEV_SERVER turn the dev server on in production and off in development', function (): void {
    $_ENV['APP_ENV'] = 'production';
    $_ENV['VITE_USE_DEV_SERVER'] = 'true';

    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeTrue();

    $_ENV['APP_ENV'] = 'development';
    $_ENV['VITE_USE_DEV_SERVER'] = 'false';

    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeFalse();
});

it('renders manifest tags when no environment is set', function (): void {
    $this->project = createIntegrationProject(['core', 'config', 'vite']);

    makeIntegrationDirectory("$this->project/public/build/.vite");
    file_put_contents(
        "$this->project/public/build/.vite/manifest.json",
        '{"app.js": {"file": "assets/app.123.js", "isEntry": true}}',
    );

    $this->app = Application::boot($this->project);

    expect($this->app->container->get(Vite::class)->headTags('app.js'))
        ->toBe('<script type="module" src="/build/assets/app.123.js"></script>');
});

it('lets use_dev_server in the app config turn the dev server off', function (): void {
    $_ENV['APP_ENV'] = 'local';
    $this->project = createIntegrationProject(['core', 'config', 'vite']);

    makeIntegrationDirectory("$this->project/config");
    file_put_contents(
        "$this->project/config/vite.php",
        "<?php\n\nreturn ['use_dev_server' => false];\n",
    );

    $this->app = Application::boot($this->project);

    expect($this->app->container->get(Vite::class)->useDevServer())->toBeFalse();
});

it('rejects an old key in the config of a booted app', function (): void {
    $this->project = createIntegrationProject(['core', 'config', 'vite']);

    makeIntegrationDirectory("$this->project/config");
    file_put_contents(
        "$this->project/config/vite.php",
        "<?php\n\nreturn ['useDevServer' => false];\n",
    );

    $this->app = Application::boot($this->project);

    expect($this->app->container->get(Vite::class)->useDevServer(...))
        ->toThrow(ViteConfigurationException::class, '"vite.useDevServer" is now "vite.use_dev_server"');
});

it('derives vite.use_dev_server from APP_ENV when VITE_USE_DEV_SERVER is unset', function (): void {
    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeFalse();

    $_ENV['APP_ENV'] = 'production';

    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeFalse();
});

it('lets VITE_USE_DEV_SERVER override APP_ENV', function (): void {
    $_ENV['APP_ENV'] = 'production';
    $_ENV['VITE_USE_DEV_SERVER'] = 'on';

    expect((require VITE_CONFIG_FILE)['use_dev_server'])->toBeTrue();
});

it('rejects an unrecognised VITE_USE_DEV_SERVER value', function (): void {
    $_ENV['VITE_USE_DEV_SERVER'] = 'sometimes';

    expect(fn (): array => require VITE_CONFIG_FILE)
        ->toThrow(ConfigException::class, 'Environment variable "VITE_USE_DEV_SERVER" must be a boolean');
});
