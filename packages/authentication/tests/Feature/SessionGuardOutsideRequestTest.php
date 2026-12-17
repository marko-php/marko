<?php

declare(strict_types=1);

namespace Marko\Authentication\Tests\Feature\SessionGuardOutsideRequest;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Core\Application;
use Marko\Session\Contracts\SessionHandlerInterface;
use Marko\Session\Middleware\SessionMiddleware;
use Marko\Session\SessionIdGenerator;
use Marko\Testing\Http\TestClient;

/**
 * Records every call the session layer makes to its storage handler.
 */
class SpyHandler implements SessionHandlerInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $stored = [];

    public function open(
        string $path,
        string $name,
    ): bool {
        $this->calls[] = 'open';

        return true;
    }

    public function close(): bool
    {
        $this->calls[] = 'close';

        return true;
    }

    public function read(
        string $id,
    ): string|false {
        $this->calls[] = 'read';

        return $this->stored[$id] ?? '';
    }

    public function write(
        string $id,
        string $data,
    ): bool {
        $this->calls[] = 'write';
        $this->stored[$id] = $data;

        return true;
    }

    public function destroy(
        string $id,
    ): bool {
        $this->calls[] = 'destroy';
        unset($this->stored[$id]);

        return true;
    }

    public function gc(
        int $max_lifetime,
    ): int|false {
        $this->calls[] = 'gc';

        return 0;
    }

    public function create_sid(): string
    {
        return new SessionIdGenerator()->generate();
    }

    public function validateId(
        string $id,
    ): bool {
        $this->calls[] = 'validateId';

        return isset($this->stored[$id]);
    }

    public function updateTimestamp(
        string $id,
        string $data,
    ): bool {
        $this->calls[] = 'updateTimestamp';

        return true;
    }

    public function update(
        string $id,
        string $data,
    ): bool {
        $this->calls[] = 'update';

        if (!isset($this->stored[$id])) {
            return false;
        }

        $this->stored[$id] = $data;

        return true;
    }
}

/**
 * Build a project whose vendor/marko/* link to this monorepo, with the real session
 * driver, SessionMiddleware and QueuedCookiesMiddleware, and a spy in place of the
 * session storage handler.
 *
 * The module app/shop holds GuardProbe, the probe route and the given classes. Each
 * entry of $modules is a further app module without a `require`, so its `sequence`
 * can run before the modules it names. __NS__ in a class body stands for the
 * namespace of the project.
 *
 * @param array<string, string> $shopClasses Class name => class body
 * @param array<string, array{sequence?: array<string, list<string>>, globalMiddleware?: list<string>, classes: array<string, string>}> $modules Module name => module
 * @return array{base: string, namespace: string}
 */
function sessionGuardProject(
    array $shopClasses = [],
    array $modules = [],
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-session-guard-' . bin2hex(random_bytes(6));
    $namespace = 'SessionGuardOutside' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/storage/sessions", 0755, true);

    $packages = [
        'core',
        'routing',
        'config',
        'clock',
        'session',
        'session-file',
        'cache',
        'cache-array',
        'authentication',
    ];

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/authentication.php",
        <<<'PHP'
            <?php

            return [
                'default' => ['guard' => 'main', 'provider' => 'users'],
                'guards' => ['main' => ['driver' => 'session', 'provider' => 'users']],
                'password' => ['bcrypt' => ['cost' => 5]],
            ];
            PHP,
    );

    sessionGuardModule($base, $namespace, 'shop', [
        'require' => ['marko/authentication' => '*'],
        'classes' => $shopClasses + [
            'GuardProbe' => <<<'PHP'
                use Marko\Authentication\AuthManager;
                use Throwable;

                class GuardProbe
                {
                    /**
                     * @return array<string, array<int, mixed>>
                     */
                    public static function run(
                        AuthManager $authManager,
                    ): array {
                        $guard = $authManager->guard();
                        $results = [];

                        foreach (['user', 'id', 'check', 'guest'] as $method) {
                            try {
                                $value = $guard->$method();
                                $results[$method] = ['returns', $method === 'user' ? $value?->getAuthIdentifier() : $value];
                            } catch (Throwable $exception) {
                                $results[$method] = ['throws', $exception::class, $exception->getMessage()];
                            }
                        }

                        return $results;
                    }
                }
                PHP,
            'LoginController' => <<<'PHP'
                use Marko\Authentication\AuthManager;
                use Marko\Routing\Attributes\Get;
                use Marko\Routing\Http\Response;

                readonly class LoginController
                {
                    public function __construct(
                        private AuthManager $authManager,
                    ) {}

                    #[Get('/login')]
                    public function login(): Response
                    {
                        $this->authManager->guard()->loginById(7);

                        return new Response('logged in');
                    }
                }
                PHP,
            'ProbeController' => <<<'PHP'
                use Marko\Authentication\AuthManager;
                use Marko\Routing\Attributes\Get;
                use Marko\Routing\Http\Response;

                readonly class ProbeController
                {
                    public function __construct(
                        private AuthManager $authManager,
                    ) {}

                    #[Get('/probe')]
                    public function probe(): Response
                    {
                        return new Response(json_encode(GuardProbe::run($this->authManager)));
                    }
                }
                PHP,
        ],
        'module' => <<<'PHP'
            use Marko\Authentication\Contracts\UserProviderInterface;
            use Marko\Authentication\Tests\Feature\SessionGuardOutsideRequest\SpyHandler;
            use Marko\Session\Contracts\SessionHandlerInterface;
            use Marko\Testing\Fake\FakeAuthenticatable;
            use Marko\Testing\Fake\FakeUserProvider;

            return [
                'bindings' => [
                    SessionHandlerInterface::class => SpyHandler::class,
                    UserProviderInterface::class => fn (): UserProviderInterface => new FakeUserProvider([
                        7 => new FakeAuthenticatable(7),
                    ]),
                ],
                'singletons' => [
                    SessionHandlerInterface::class,
                ],
            ];
            PHP,
    ]);

    foreach ($modules as $name => $module) {
        sessionGuardModule($base, $namespace, $name, $module);
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Write one app module: composer.json, module.php and one file per class.
 *
 * @param array{require?: array<string, string>, sequence?: array<string, list<string>>, globalMiddleware?: list<string>, classes: array<string, string>, module?: string} $module
 */
function sessionGuardModule(
    string $base,
    string $namespace,
    string $name,
    array $module,
): void {
    $moduleNamespace = $namespace . '\\' . ucfirst($name);
    mkdir("$base/app/$name/src", 0755, true);

    file_put_contents(
        "$base/app/$name/composer.json",
        json_encode([
            'name' => "app/$name",
            'require' => $module['require'] ?? [],
            'autoload' => ['psr-4' => ["$moduleNamespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    $manifest = array_filter([
        'sequence' => $module['sequence'] ?? [],
        'globalMiddleware' => array_map(
            fn (string $class): string => "$moduleNamespace\\$class",
            $module['globalMiddleware'] ?? [],
        ),
    ]);

    file_put_contents(
        "$base/app/$name/module.php",
        "<?php\n\ndeclare(strict_types=1);\n\n" . ($module['module'] ?? 'return ' . var_export(
            $manifest,
            true,
        ) . ';') . "\n",
    );

    foreach ($module['classes'] as $class => $body) {
        file_put_contents(
            "$base/app/$name/src/$class.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $moduleNamespace;\n\n" . str_replace(
                '__NS__',
                $namespace,
                $body,
            ) . "\n",
        );
    }
}

/**
 * Delete a project built by sessionGuardProject(). Symlinks are unlinked, never followed.
 */
function sessionGuardCleanup(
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
            sessionGuardCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('SessionGuard outside a request', function (): void {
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
            sessionGuardCleanup($this->base);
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

    it(
        'returns false from check and true from guest outside a request without calling the session handler',
        function (): void {
            $project = sessionGuardProject();
            $this->base = $project['base'];
            $this->app = Application::boot($this->base);
            $guard = $this->app->container->get(AuthManager::class)->guard();
            /** @var SpyHandler $handler */
            $handler = $this->app->container->get(SessionHandlerInterface::class);

            expect($guard->check())->toBeFalse()
                ->and($guard->guest())->toBeTrue()
                ->and($handler)->toBeInstanceOf(SpyHandler::class)
                ->and($handler->calls)->toBeEmpty();
        },
    );

    it('throws an AuthException from user and id outside a request', function (): void {
        $project = sessionGuardProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $guard = $this->app->container->get(AuthManager::class)->guard();
        /** @var SpyHandler $handler */
        $handler = $this->app->container->get(SessionHandlerInterface::class);

        expect(fn () => $guard->user())->toThrow(AuthException::class, 'no HTTP request is being handled')
            ->and(fn () => $guard->id())->toThrow(AuthException::class, 'no HTTP request is being handled')
            ->and($handler->calls)->toBeEmpty();
    });

    it('suggests passing the user id to the job or asking check first', function (): void {
        $project = sessionGuardProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $guard = $this->app->container->get(AuthManager::class)->guard();

        try {
            $guard->user();
            $suggestion = '';
        } catch (AuthException $exception) {
            $suggestion = $exception->getSuggestion();
        }

        expect($suggestion)->toContain('Pass the user\'s id to the job or command')
            ->toContain('ask check() first');
    });

    it(
        'throws from all four methods in a global middleware that runs before SessionMiddleware, naming the middleware',
        function (): void {
            $project = sessionGuardProject(modules: [
                'early' => [
                    'sequence' => ['before' => ['marko/session-file', 'marko/authentication']],
                    'globalMiddleware' => ['EarlyMiddleware'],
                    'classes' => ['EarlyMiddleware' => sessionGuardProbeMiddleware()],
                ],
            ]);
            $this->base = $project['base'];
            $this->app = Application::boot($this->base);

            $results = TestClient::forApplication($this->app)->get('/probe')->json();

            expectEveryMethodToNameSessionMiddleware($results);
        },
    );

    it('throws from all four methods on a route without SessionMiddleware, naming the middleware', function (): void {
        $project = sessionGuardProject([
            'BareController' => <<<'PHP'
                use Marko\Authentication\AuthManager;
                use Marko\Routing\Attributes\Get;
                use Marko\Routing\Attributes\WithoutMiddleware;
                use Marko\Routing\Http\Response;
                use Marko\Session\Middleware\SessionMiddleware;

                readonly class BareController
                {
                    public function __construct(
                        private AuthManager $authManager,
                    ) {}

                    #[Get('/bare')]
                    #[WithoutMiddleware(SessionMiddleware::class)]
                    public function bare(): Response
                    {
                        return new Response(json_encode(GuardProbe::run($this->authManager)));
                    }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $results = TestClient::forApplication($this->app)->get('/bare')->json();

        expectEveryMethodToNameSessionMiddleware($results);
    });

    it('throws from all four methods for a request no route matches, naming the middleware', function (): void {
        $project = sessionGuardProject(modules: [
            'early' => [
                'globalMiddleware' => ['EarlyMiddleware'],
                'classes' => ['EarlyMiddleware' => sessionGuardProbeMiddleware('#[RunsOnUnmatched]')],
            ],
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $results = TestClient::forApplication($this->app)->get('/no-such-route')->json();

        expectEveryMethodToNameSessionMiddleware($results);
    });

    it('reads the session before QueuedCookiesMiddleware has run', function (): void {
        $project = sessionGuardProject(modules: [
            'between' => [
                'sequence' => [
                    'after' => ['marko/session-file'],
                    'before' => ['marko/authentication'],
                ],
                'globalMiddleware' => ['EarlyMiddleware'],
                'classes' => ['EarlyMiddleware' => sessionGuardProbeMiddleware()],
            ],
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);

        $client->get('/login');
        $results = $client->get('/probe')->json();

        expect($results['user'])->toBe(['returns', 7])
            ->and($results['id'])->toBe(['returns', 7])
            ->and($results['check'])->toBe(['returns', true])
            ->and($results['guest'])->toBe(['returns', false]);
    });

    it('is outside a request again after the request state was reset', function (): void {
        $project = sessionGuardProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app);
        $client->get('/login');
        $guard = $this->app->container->get(AuthManager::class)->guard();

        $client->resetRequestState();

        expect($guard->check())->toBeFalse()
            ->and($guard->guest())->toBeTrue()
            ->and(fn () => $guard->user())->toThrow(AuthException::class, 'no HTTP request is being handled');
    });
});

/**
 * @param array<string, array<int, mixed>> $results
 */
function expectEveryMethodToNameSessionMiddleware(
    array $results,
): void {
    foreach (['user', 'id', 'check', 'guest'] as $method) {
        expect($results[$method][0])->toBe('throws')
            ->and($results[$method][1])->toBe(AuthException::class)
            ->and($results[$method][2])->toContain(SessionMiddleware::class);
    }
}

/**
 * A global middleware that answers with what GuardProbe finds.
 */
function sessionGuardProbeMiddleware(
    string $attribute = '',
): string {
    $body = <<<'PHP'
        use Marko\Authentication\AuthManager;
        use Marko\Routing\Attributes\RunsOnUnmatched;
        use Marko\Routing\Http\Request;
        use Marko\Routing\Http\Response;
        use Marko\Routing\Middleware\MiddlewareInterface;
        use __NS__\Shop\GuardProbe;

        __ATTRIBUTE__
        readonly class EarlyMiddleware implements MiddlewareInterface
        {
            public function __construct(
                private AuthManager $authManager,
            ) {}

            public function handle(
                Request $request,
                callable $next,
            ): Response {
                if ($request->path() === '/login') {
                    return $next($request);
                }

                return new Response(json_encode(GuardProbe::run($this->authManager)));
            }
        }
        PHP;

    return str_replace('__ATTRIBUTE__', $attribute, $body);
}
