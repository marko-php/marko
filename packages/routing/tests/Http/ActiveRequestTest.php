<?php

declare(strict_types=1);

namespace Marko\Routing\Tests\Http;

use Marko\Core\Application;
use Marko\Core\Container\Container;
use Marko\Core\RequestStateResetter;
use Marko\Routing\Http\ActiveRequest;
use Marko\Routing\Http\Request;
use Marko\Routing\RouteCollection;
use Marko\Routing\RouteMatcher;
use Marko\Routing\Router;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module that
 * has a controller and a global middleware recording what the ActiveRequest says.
 *
 * @param array<int, string> $packages
 * @return array{base: string, namespace: string}
 */
function activeRequestProject(
    array $packages,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-active-request-' . bin2hex(random_bytes(6));
    $namespace = 'ActiveRequestProbe' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/probe/src", 0755, true);

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/app/probe/composer.json",
        json_encode([
            'name' => 'app/probe',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    file_put_contents(
        "$base/app/probe/module.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            return [
                'globalMiddleware' => [
                    $namespace\\RecordingMiddleware::class,
                ],
            ];
            PHP,
    );

    $classes = [
        'ProbeLog' => <<<'PHP'
            class ProbeLog
            {
                public static bool $activeInMiddleware = false;

                public static ?object $requestInMiddleware = null;

                public static ?object $instanceInMiddleware = null;
            }
            PHP,
        'RecordingMiddleware' => <<<'PHP'
            use Marko\Routing\Attributes\RunsOnUnmatched;
            use Marko\Routing\Http\ActiveRequest;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;
            use Marko\Routing\Middleware\MiddlewareInterface;

            #[RunsOnUnmatched]
            readonly class RecordingMiddleware implements MiddlewareInterface
            {
                public function __construct(
                    private ActiveRequest $activeRequest,
                ) {}

                public function handle(
                    Request $request,
                    callable $next,
                ): Response {
                    ProbeLog::$activeInMiddleware = $this->activeRequest->isActive();
                    ProbeLog::$requestInMiddleware = $this->activeRequest->get();
                    ProbeLog::$instanceInMiddleware = $this->activeRequest;

                    return $next($request);
                }
            }
            PHP,
        'ProbeController' => <<<'PHP'
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;

            class ProbeController
            {
                #[Get('/probe')]
                public function show(): Response
                {
                    return new Response('probe');
                }
            }
            PHP,
    ];

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/probe/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by activeRequestProject(). Symlinks are unlinked, never followed.
 */
function activeRequestCleanup(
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
            activeRequestCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * The class holding what the recording middleware of the probe project saw.
 */
function activeRequestProbeLog(
    string $namespace,
): string {
    return $namespace . '\ProbeLog';
}

describe('ActiveRequest', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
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
            activeRequestCleanup($this->base);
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

    it('is active in the first global middleware of a booted application', function (): void {
        $project = activeRequestProject(['core', 'routing', 'config', 'clock']);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $log = activeRequestProbeLog($project['namespace']);

        $this->app->router->handle(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/probe']));

        expect($log::$activeInMiddleware)->toBeTrue();
    });

    it('is not active in a booted application that handles no request', function (): void {
        $project = activeRequestProject(['core', 'routing', 'config', 'clock']);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $activeRequest = $this->app->container->get(ActiveRequest::class);

        expect($activeRequest->isActive())->toBeFalse()
            ->and($activeRequest->get())->toBeNull();
    });

    it(
        'shares one active request between the router and the container when the routing module is not loaded',
        function (): void {
            $project = activeRequestProject(['core', 'config', 'clock']);
            $this->base = $project['base'];
            $this->app = Application::boot($this->base);
            $log = activeRequestProbeLog($project['namespace']);

            $this->app->router->handle(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/probe']));

            expect($log::$instanceInMiddleware)->toBe($this->app->container->get(ActiveRequest::class))
                ->and($log::$activeInMiddleware)->toBeTrue();
        },
    );

    it('is active for a request no route matches', function (): void {
        $project = activeRequestProject(['core', 'routing', 'config', 'clock']);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $log = activeRequestProbeLog($project['namespace']);

        $response = $this->app->router->handle(
            new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/missing']),
        );

        expect($response->statusCode())->toBe(404)
            ->and($log::$activeInMiddleware)->toBeTrue();
    });

    it('gives the request that the router received', function (): void {
        $project = activeRequestProject(['core', 'routing', 'config', 'clock']);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $log = activeRequestProbeLog($project['namespace']);
        $request = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/probe']);

        $this->app->router->handle($request);

        expect($log::$requestInMiddleware)->toBe($request);
    });

    it('stays active after the router returned the response', function (): void {
        $project = activeRequestProject(['core', 'routing', 'config', 'clock']);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $request = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/probe']);

        $this->app->router->handle($request);
        $activeRequest = $this->app->container->get(ActiveRequest::class);

        expect($activeRequest->isActive())->toBeTrue()
            ->and($activeRequest->get())->toBe($request);
    });

    it('is not active after the request state was reset', function (): void {
        $project = activeRequestProject(['core', 'routing', 'config', 'clock']);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $this->app->router->handle(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/probe']));
        new RequestStateResetter($this->app->container)->reset();
        $activeRequest = $this->app->container->get(ActiveRequest::class);

        expect($activeRequest->isActive())->toBeFalse()
            ->and($activeRequest->get())->toBeNull();
    });

    it('handles a request with a router built without an active request', function (): void {
        $router = new Router(new RouteMatcher(new RouteCollection()), new Container());

        $response = $router->handle(new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/missing']));

        expect($response->statusCode())->toBe(404);
    });
});
