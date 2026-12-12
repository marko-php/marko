<?php

declare(strict_types=1);

namespace Marko\RateLimiter\Tests\Feature\TrustedProxy;

use Marko\Core\Application;
use Marko\Core\Error\BootstrapErrorHandler;
use Marko\Routing\Exceptions\TrustedProxyException;
use Marko\Routing\Http\Request;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding a controller limited to one request per visitor, so the real module.php
 * files and the real router run.
 *
 * @param array<string, mixed> $routing the project's config/routing.php
 * @param array<string, mixed> $ratelimiter the project's config/ratelimiter.php
 * @return array{base: string}
 */
function rateLimiterProxyProject(
    array $routing = [],
    array $ratelimiter = [],
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "RateLimiterProxy$id";
    $base = sys_get_temp_dir() . "/marko-ratelimiter-proxy-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'routing', 'config', 'clock', 'cache', 'cache-array', 'ratelimiter'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/config/routing.php", '<?php return ' . var_export($routing, true) . ';');
    file_put_contents("$base/config/ratelimiter.php", '<?php return ' . var_export($ratelimiter, true) . ';');

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));

    // One counter store for the whole process, as a real cache driver is.
    file_put_contents("$base/app/shop/module.php", <<<'PHP'
        <?php

        declare(strict_types=1);

        use Marko\Cache\Contracts\CacheInterface;

        return [
            'singletons' => [CacheInterface::class],
        ];
        PHP);

    file_put_contents("$base/app/shop/src/ShopController.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\RateLimiter\\Attributes\\RateLimit;
        use Marko\\RateLimiter\\Middleware\\RateLimitMiddleware;
        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Attributes\\Middleware;
        use Marko\\Routing\\Http\\Response;

        class ShopController
        {
            #[Get('/limited')]
            #[Middleware(RateLimitMiddleware::class)]
            #[RateLimit(maxAttempts: 1, decaySeconds: 60)]
            public function limited(): Response
            {
                return new Response('ok');
            }
        }
        PHP);

    return ['base' => $base];
}

/**
 * Delete a project built by rateLimiterProxyProject(). Symlinks are unlinked, never followed.
 */
function rateLimiterProxyCleanup(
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
            rateLimiterProxyCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * A GET request to the limited route as the web server hands it over.
 *
 * @param array<string, string> $server
 */
function rateLimiterProxyRequest(
    array $server = [],
): Request {
    return new Request(server: [
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => '/limited',
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_HOST' => 'shop.example',
        ...$server,
    ]);
}

describe('rate limiting behind a trusted proxy', function (): void {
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
            rateLimiterProxyCleanup($this->base);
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

    it('counts two visitors behind a proxy from routing.trusted_proxies separately', function (): void {
        $this->base = rateLimiterProxyProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);
        $router = $this->app->router;

        $first = $router->handle(rateLimiterProxyRequest(['HTTP_X_FORWARDED_FOR' => '203.0.113.9']));
        $second = $router->handle(rateLimiterProxyRequest(['HTTP_X_FORWARDED_FOR' => '198.51.100.4']));
        $again = $router->handle(rateLimiterProxyRequest(['HTTP_X_FORWARDED_FOR' => '203.0.113.9']));

        expect($first->statusCode())->toBe(200)
            ->and($second->statusCode())->toBe(200)
            ->and($again->statusCode())->toBe(429);
    });

    it('counts a visitor once however many addresses it puts in X-Forwarded-For', function (): void {
        $this->base = rateLimiterProxyProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);
        $router = $this->app->router;

        $first = $router->handle(rateLimiterProxyRequest([
            'HTTP_X_FORWARDED_FOR' => '192.0.2.1, 203.0.113.9',
        ]));
        $second = $router->handle(rateLimiterProxyRequest([
            'HTTP_X_FORWARDED_FOR' => '192.0.2.2, 198.51.100.77, 203.0.113.9',
        ]));

        expect($first->statusCode())->toBe(200)
            ->and($second->statusCode())->toBe(429);
    });

    it('counts a direct visitor by its own address whatever headers it sends', function (): void {
        $this->base = rateLimiterProxyProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);
        $router = $this->app->router;

        $first = $router->handle(rateLimiterProxyRequest([
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.1',
        ]));
        $second = $router->handle(rateLimiterProxyRequest([
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.2',
            'HTTP_FORWARDED' => 'for=192.0.2.3',
        ]));
        $other = $router->handle(rateLimiterProxyRequest([
            'REMOTE_ADDR' => '198.51.100.8',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.1',
        ]));

        expect($first->statusCode())->toBe(200)
            ->and($second->statusCode())->toBe(429)
            ->and($other->statusCode())->toBe(200);
    });

    it('fails the boot when ratelimiter.trusted_proxies lists a proxy and names routing.trusted_proxies', function (
        mixed $old,
    ): void {
        $this->base = rateLimiterProxyProject(ratelimiter: ['trusted_proxies' => $old])['base'];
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
            ->and($thrown->getMessage())->toContain('ratelimiter.trusted_proxies')
            ->and($thrown->getSuggestion())->toContain('routing.trusted_proxies');
    })->with([
        'a list' => [['10.0.0.1']],
        'a string' => ['10.0.0.1'],
        'null' => [null],
    ]);

    it('boots when ratelimiter.trusted_proxies is an empty list', function (): void {
        $this->base = rateLimiterProxyProject(ratelimiter: ['trusted_proxies' => []])['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->router->handle(rateLimiterProxyRequest())->statusCode())->toBe(200);
    });
});
