<?php

declare(strict_types=1);

namespace Marko\Debugbar\Tests\TrustedProxy;

use Marko\Core\Application;
use Marko\Core\Error\BootstrapErrorHandler;
use Marko\Debugbar\Access\AccessGate;
use Marko\Routing\Exceptions\TrustedProxyException;

/**
 * Build a project whose vendor/marko/* link to this monorepo, so the real module.php files run:
 * the debugbar gate then comes from the container, with the shared trusted proxy setting.
 *
 * @param array<string, mixed> $routing the project's config/routing.php
 * @param array<string, mixed> $debugbar the project's config/debugbar.php
 * @return array{base: string}
 */
function debugbarProxyProject(
    array $routing = [],
    array $debugbar = [],
): array {
    $root = dirname(__DIR__, 3);
    $base = sys_get_temp_dir() . '/marko-debugbar-proxy-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app", 0755, true);

    foreach (['core', 'routing', 'config', 'debugbar'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/config/routing.php", '<?php return ' . var_export($routing, true) . ';');
    file_put_contents("$base/config/debugbar.php", '<?php return ' . var_export($debugbar, true) . ';');

    return ['base' => $base];
}

/**
 * Delete a project built by debugbarProxyProject(). Symlinks are unlinked, never followed.
 */
function debugbarProxyCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            debugbarProxyCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('the debugbar gate behind a trusted proxy', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (
            [
                'APP_ENV',
                'MARKO_ENV',
                'DISCOVERY_CACHE_ENABLED',
                'DISCOVERY_CACHE_PATH',
                'ROUTING_TRUSTED_PROXIES',
                'ROUTING_TRUSTED_PROXY_HEADERS',
            ] as $key
        ) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            debugbarProxyCleanup($this->base);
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

    it('checks the visitor\'s address behind a proxy from routing.trusted_proxies', function (): void {
        $this->base = debugbarProxyProject(
            routing: ['trusted_proxies' => ['10.0.0.2']],
            debugbar: ['enabled' => true],
        )['base'];
        $this->app = Application::boot($this->base);
        $gate = $this->app->container->get(AccessGate::class);

        $local = $gate->clientAllowed([
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_FOR' => '127.0.0.1',
        ]);
        $stranger = $gate->clientAllowed([
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_HOST' => 'localhost',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        ]);

        expect($local)->toBeTrue()
            ->and($stranger)->toBeFalse();
    });

    it('fails the boot when debugbar.route.trusted_proxies lists a proxy and names routing.trusted_proxies', function (
        mixed $old,
        bool $enabled,
    ): void {
        $this->base = debugbarProxyProject(
            debugbar: ['enabled' => $enabled, 'route' => ['trusted_proxies' => $old]],
        )['base'];
        $handler = new BootstrapErrorHandler();
        $app = new Application(
            vendorPath: $this->base . '/vendor',
            modulesPath: $this->base . '/modules',
            appPath: $this->base . '/app',
            bootstrapErrorHandler: $handler,
        );

        try {
            $app->initialize();
            $thrown = null;
        } catch (TrustedProxyException $exception) {
            $thrown = $exception;
        } finally {
            $handler->unregister();
        }

        expect($thrown)->toBeInstanceOf(TrustedProxyException::class)
            ->and($thrown->getMessage())->toContain('debugbar.route.trusted_proxies')
            ->and($thrown->getSuggestion())->toContain('routing.trusted_proxies');
    })->with([
        'a list' => [['10.0.0.1'], true],
        'a string' => ['10.0.0.1', true],
        'null' => [null, true],
        'a list with the debugbar off' => [['10.0.0.1'], false],
        'a string with the debugbar off' => ['10.0.0.1', false],
        'null with the debugbar off' => [null, false],
    ]);

    it('boots when debugbar.route.trusted_proxies is an empty list', function (): void {
        $this->base = debugbarProxyProject(
            debugbar: ['enabled' => true, 'route' => ['trusted_proxies' => []]],
        )['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(AccessGate::class))->toBeInstanceOf(AccessGate::class);
    });
});
