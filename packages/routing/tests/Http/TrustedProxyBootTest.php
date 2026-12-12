<?php

declare(strict_types=1);

namespace Marko\Routing\Tests\Http\TrustedProxyBoot;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Application;
use Marko\Routing\Exceptions\TrustedProxyException;
use Marko\Routing\Http\ActiveRequest;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Http\TrustedProxies;
use Marko\Routing\Signing\UrlSignerInterface;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding a controller that reports what the request believes and a route behind
 * ValidSignatureMiddleware, so the real module.php files and the real router run.
 *
 * @param array<string, mixed> $routing the project's config/routing.php, next to a signing key
 * @param list<string> $packages the packages to link
 * @return array{base: string}
 */
function trustedProxyBootProject(
    array $routing = [],
    array $packages = ['core', 'routing', 'config', 'clock'],
): array {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "TrustedProxyBoot$id";
    $base = sys_get_temp_dir() . "/marko-trusted-proxy-boot-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/routing.php",
        '<?php return ' . var_export([
            'signing' => ['key' => str_repeat('k', 32)],
            ...$routing,
        ], true) . ';',
    );

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));

    file_put_contents("$base/app/shop/src/ShopController.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Attributes\\Middleware;
        use Marko\\Routing\\Http\\Request;
        use Marko\\Routing\\Http\\Response;
        use Marko\\Routing\\Middleware\\ValidSignatureMiddleware;

        class ShopController
        {
            #[Get('/signed')]
            #[Middleware(ValidSignatureMiddleware::class)]
            public function signed(): Response
            {
                return new Response('signed');
            }

            #[Get('/whoami')]
            public function whoami(
                Request \$request,
            ): Response {
                return Response::json([
                    'ip' => \$request->ip(),
                    'scheme' => \$request->scheme(),
                    'host' => \$request->host(),
                    'peer' => \$request->server('REMOTE_ADDR'),
                ]);
            }
        }
        PHP);

    return ['base' => $base];
}

/**
 * Delete a project built by trustedProxyBootProject(). Symlinks are unlinked, never followed.
 */
function trustedProxyBootCleanup(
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
            trustedProxyBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * A GET request as the web server hands it over: a peer, a Host header and the given extra variables.
 *
 * @param array<string, string> $server
 * @param array<string, mixed> $query
 */
function trustedProxyBootRequest(
    string $path,
    array $server = [],
    array $query = [],
): Request {
    return new Request(
        server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $path,
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_HOST' => 'shop.example',
            ...$server,
        ],
        query: $query,
    );
}

/**
 * The request to a URL the app signed.
 *
 * @param array<string, string> $server
 */
function trustedProxyBootSignedRequest(
    Application $app,
    string $url,
    array $server = [],
): Request {
    $signed = $app->container->get(UrlSignerInterface::class)->sign($url);
    $query = [];
    parse_str((string) parse_url($signed, PHP_URL_QUERY), $query);

    return trustedProxyBootRequest((string) parse_url($signed, PHP_URL_PATH), $server, $query);
}

/**
 * @return array<string, mixed>
 */
function trustedProxyBootJson(
    Response $response,
): array {
    return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
}

describe('trusted proxies through the booted app', function (): void {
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
            trustedProxyBootCleanup($this->base);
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

    it('verifies a URL signed as https behind a trusted proxy that ends TLS', function (): void {
        $this->base = trustedProxyBootProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);

        $request = trustedProxyBootSignedRequest($this->app, 'https://shop.example/signed', [
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        expect($this->app->router->handle($request)->statusCode())->toBe(200);
    });

    it('gives controllers the visitor\'s address, scheme and host from a Forwarded header', function (): void {
        $this->base = trustedProxyBootProject([
            'trusted_proxies' => ['10.0.0.1'],
            'trusted_proxy_headers' => 'forwarded',
        ])['base'];
        $this->app = Application::boot($this->base);

        $response = $this->app->router->handle(trustedProxyBootRequest('/whoami', [
            'HTTP_FORWARDED' => 'for=203.0.113.9;proto=https;host=www.example.com',
        ]));

        expect(trustedProxyBootJson($response))->toBe([
            'ip' => '203.0.113.9',
            'scheme' => 'https',
            'host' => 'www.example.com',
            'peer' => '10.0.0.1',
        ]);
    });

    it('rejects a URL signed as https when an untrusted peer claims https', function (): void {
        $this->base = trustedProxyBootProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);

        $request = trustedProxyBootSignedRequest($this->app, 'https://shop.example/signed', [
            'REMOTE_ADDR' => '198.51.100.7',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        expect($this->app->router->handle($request)->statusCode())->toBe(403);
    });

    it('gives controllers the visitor\'s address, scheme and host and the raw peer', function (): void {
        $this->base = trustedProxyBootProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);

        $response = $this->app->router->handle(trustedProxyBootRequest('/whoami', [
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'www.example.com',
        ]));

        expect(trustedProxyBootJson($response))->toBe([
            'ip' => '203.0.113.9',
            'scheme' => 'https',
            'host' => 'www.example.com',
            'peer' => '10.0.0.1',
        ]);
    });

    it('reads the proxies from ROUTING_TRUSTED_PROXIES', function (): void {
        $_ENV['ROUTING_TRUSTED_PROXIES'] = '192.168.0.1, 10.0.0.0/8';
        putenv('ROUTING_TRUSTED_PROXIES=192.168.0.1, 10.0.0.0/8');
        $this->base = trustedProxyBootProject()['base'];
        $this->app = Application::boot($this->base);

        $response = $this->app->router->handle(trustedProxyBootRequest('/whoami', [
            'REMOTE_ADDR' => '10.20.30.40',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        ]));

        expect(trustedProxyBootJson($response)['ip'])->toBe('203.0.113.9');
    });

    it('ignores every forwarded header when no proxy is configured', function (): void {
        $this->base = trustedProxyBootProject()['base'];
        $this->app = Application::boot($this->base);

        $response = $this->app->router->handle(trustedProxyBootRequest('/whoami', [
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'www.example.com',
            'HTTP_FORWARDED' => 'for=203.0.113.9;proto=https;host=www.example.com',
        ]));

        expect(trustedProxyBootJson($response))->toBe([
            'ip' => '10.0.0.1',
            'scheme' => 'http',
            'host' => 'shop.example',
            'peer' => '10.0.0.1',
        ]);
    });

    it('handles a forwarded request when the routing module is not loaded', function (): void {
        $this->base = trustedProxyBootProject(packages: ['core', 'config'])['base'];
        $this->app = Application::boot($this->base);

        $response = $this->app->router->handle(trustedProxyBootRequest('/whoami', [
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        expect($response->statusCode())->toBe(200)
            ->and(trustedProxyBootJson($response)['ip'])->toBe('10.0.0.1')
            ->and(trustedProxyBootJson($response)['scheme'])->toBe('http');
    });

    it('handles a forwarded request when no config repository is bound', function (): void {
        $this->base = trustedProxyBootProject(packages: ['core'])['base'];
        $this->app = Application::boot($this->base);

        $response = $this->app->router->handle(trustedProxyBootRequest('/whoami', [
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        ]));

        expect($response->statusCode())->toBe(200)
            ->and(trustedProxyBootJson($response)['ip'])->toBe('10.0.0.1');
    });

    it('does not build the config repository at boot or for a request without forwarded headers', function (): void {
        $this->base = trustedProxyBootProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->resolvedInstances())->not->toHaveKey(ConfigRepositoryInterface::class);

        $response = $this->app->router->handle(trustedProxyBootRequest('/whoami'));

        expect($response->statusCode())->toBe(200)
            ->and($this->app->container->resolvedInstances())->not->toHaveKey(ConfigRepositoryInterface::class)
            ->and($this->app->container->resolvedInstances())->not->toHaveKey(TrustedProxies::class);
    });

    it('shares one TrustedProxies between the router and the container', function (): void {
        $this->base = trustedProxyBootProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);

        $this->app->router->handle(trustedProxyBootRequest('/whoami', ['HTTP_X_FORWARDED_FOR' => '203.0.113.9']));

        expect($this->app->container->resolvedInstances())->toHaveKey(TrustedProxies::class)
            ->and($this->app->container->get(TrustedProxies::class))
            ->toBe($this->app->container->resolvedInstances()[TrustedProxies::class]);
    });

    it('records the resolved request as the active request', function (): void {
        $this->base = trustedProxyBootProject(['trusted_proxies' => ['10.0.0.1']])['base'];
        $this->app = Application::boot($this->base);

        $this->app->router->handle(trustedProxyBootRequest('/whoami', ['HTTP_X_FORWARDED_FOR' => '203.0.113.9']));

        expect($this->app->container->get(ActiveRequest::class)->get()?->ip())->toBe('203.0.113.9');
    });

    it('throws on a forwarded request when a trusted proxy is invalid and names the value', function (): void {
        $this->base = trustedProxyBootProject(['trusted_proxies' => ['10.0.0.1', 'not-an-ip']])['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->router->handle(trustedProxyBootRequest('/whoami'))->statusCode())->toBe(200)
            ->and(fn () => $this->app->router->handle(trustedProxyBootRequest('/whoami', [
                'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            ])))->toThrow(TrustedProxyException::class, "Invalid routing.trusted_proxies entry: 'not-an-ip'");
    });

    it('throws on a forwarded request when the header family is unknown and names the value', function (): void {
        $this->base = trustedProxyBootProject([
            'trusted_proxies' => ['10.0.0.1'],
            'trusted_proxy_headers' => 'rfc7239',
        ])['base'];
        $this->app = Application::boot($this->base);

        expect(fn () => $this->app->router->handle(trustedProxyBootRequest('/whoami', [
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
        ])))->toThrow(TrustedProxyException::class, "Invalid routing.trusted_proxy_headers value: 'rfc7239'");
    });
});
