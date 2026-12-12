<?php

declare(strict_types=1);

namespace Marko\AuthenticationToken\Tests\Feature\TokenGuardOutsideRequest;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Exceptions\AuthException;
use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;
use Marko\AuthenticationToken\Entity\PersonalAccessToken;
use Marko\Authorization\Contracts\GateInterface;
use Marko\Core\Application;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Http\TestClient;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with the real token guard
 * driver, TokenRequestMiddleware and an in-memory token repository.
 *
 * The module app/shop holds the given classes. Each entry of $modules is a further app
 * module without a `require`, so its `sequence` can run before the modules it names.
 * __NS__ in a class body stands for the namespace of the project.
 *
 * @param array<string, string> $shopClasses Class name => class body
 * @param array<string, array{sequence?: array<string, list<string>>, globalMiddleware?: list<string>, classes: array<string, string>}> $modules Module name => module
 * @return array{base: string, namespace: string}
 */
function tokenGuardProject(
    array $shopClasses = [],
    array $modules = [],
    bool $withSession = false,
    bool $withAuthorization = false,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-token-guard-' . bin2hex(random_bytes(6));
    $namespace = 'TokenGuardOutside' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    $packages = [
        'core',
        'routing',
        'config',
        'clock',
        'authentication',
        'authentication-token',
    ];

    if ($withSession) {
        mkdir("$base/storage/sessions", 0755, true);
        array_push($packages, 'session', 'session-file', 'cache', 'cache-array');
    }

    if ($withAuthorization) {
        $packages[] = 'authorization';
    }

    foreach ($packages as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/authentication.php",
        <<<'PHP'
            <?php

            return [
                'default' => ['guard' => 'api', 'provider' => 'users'],
                'guards' => [
                    'api' => ['driver' => 'token', 'provider' => 'users'],
                    'web' => ['driver' => 'session', 'provider' => 'users'],
                ],
                'password' => ['bcrypt' => ['cost' => 5]],
            ];
            PHP,
    );

    tokenGuardModule($base, $namespace, 'shop', [
        'require' => ['marko/authentication-token' => '*'],
        'classes' => $shopClasses + [
            'FailureRecorder' => <<<'PHP'
                use Marko\AuthenticationToken\Event\TokenAuthenticationFailedEvent;
                use Marko\Core\Attributes\Observer;

                #[Observer(event: TokenAuthenticationFailedEvent::class)]
                class FailureRecorder
                {
                    /** @var list<string> */
                    public static array $reasons = [];

                    public function handle(
                        TokenAuthenticationFailedEvent $event,
                    ): void {
                        self::$reasons[] = $event->reason->name;
                    }
                }
                PHP,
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
            use Marko\AuthenticationToken\Contracts\TokenRepositoryInterface;
            use Marko\AuthenticationToken\Tests\Fixtures\InMemoryTokenRepository;
            use Marko\Database\Config\DatabaseTimezoneConfig;
            use Marko\Testing\Fake\FakeAuthenticatable;
            use Marko\Testing\Fake\FakeUserProvider;

            return [
                'bindings' => [
                    TokenRepositoryInterface::class => InMemoryTokenRepository::class,
                    DatabaseTimezoneConfig::class => fn (): DatabaseTimezoneConfig => DatabaseTimezoneConfig::fromName('UTC'),
                    UserProviderInterface::class => fn (): UserProviderInterface => new FakeUserProvider([
                        7 => new FakeAuthenticatable(7),
                    ]),
                ],
                'singletons' => [
                    TokenRepositoryInterface::class,
                ],
            ];
            PHP,
    ]);

    foreach ($modules as $name => $module) {
        tokenGuardModule($base, $namespace, $name, $module);
    }

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Write one app module: composer.json, module.php and one file per class.
 *
 * @param array{require?: array<string, string>, sequence?: array<string, list<string>>, globalMiddleware?: list<string>, classes: array<string, string>, module?: string} $module
 */
function tokenGuardModule(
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
 * Delete a project built by tokenGuardProject(). Symlinks are unlinked, never followed.
 */
function tokenGuardCleanup(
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
            tokenGuardCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Store a token for user 7 in the app's token repository. The raw token is what a client sends.
 */
function tokenGuardIssue(
    Application $app,
    string $rawToken,
): void {
    $token = new PersonalAccessToken();
    $token->tokenableType = FakeAuthenticatable::class;
    $token->tokenableId = 7;
    $token->name = 'test';
    $token->tokenHash = hash('sha256', $rawToken);

    $app->container->get(TokenRepositoryInterface::class)->create($token);
}

/**
 * The reasons of every TokenAuthenticationFailedEvent the app's FailureRecorder observed.
 *
 * @param array{base: string, namespace: string} $project
 * @return list<string>
 */
function tokenGuardFailures(
    array $project,
): array {
    $recorder = $project['namespace'] . '\\Shop\\FailureRecorder';

    return $recorder::$reasons;
}

/**
 * A global middleware that answers with what GuardProbe finds.
 */
function tokenGuardProbeMiddleware(
    string $attribute = '',
    bool $afterNext = false,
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
                __NEXT__
                return new Response(json_encode(GuardProbe::run($this->authManager)));
            }
        }
        PHP;

    return str_replace(
        ['__ATTRIBUTE__', '__NEXT__'],
        [$attribute, $afterNext ? '$next($request);' : ''],
        $body,
    );
}

describe('TokenGuard outside a request', function (): void {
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
            tokenGuardCleanup($this->base);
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

    it('throws an AuthException from user and id outside a request', function (): void {
        $project = tokenGuardProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $guard = $this->app->container->get(AuthManager::class)->guard();

        expect(fn () => $guard->user())->toThrow(AuthException::class, 'no HTTP request is being handled')
            ->and(fn () => $guard->id())->toThrow(AuthException::class, 'no HTTP request is being handled');
    });

    it('returns false from check and true from guest outside a request', function (): void {
        $project = tokenGuardProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $guard = $this->app->container->get(AuthManager::class)->guard();

        expect($guard->check())->toBeFalse()
            ->and($guard->guest())->toBeTrue();
    });

    it('finds the user in a global middleware that runs before TokenRequestMiddleware', function (): void {
        $project = tokenGuardProject(modules: [
            'early' => [
                'sequence' => ['before' => ['marko/authentication-token']],
                'globalMiddleware' => ['EarlyMiddleware'],
                'classes' => ['EarlyMiddleware' => tokenGuardProbeMiddleware()],
            ],
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        tokenGuardIssue($this->app, 'secret');

        $results = TestClient::forApplication($this->app)
            ->withHeader('Authorization', 'Bearer secret')
            ->get('/probe')
            ->json();

        expect($results['user'])->toBe(['returns', 7])
            ->and($results['id'])->toBe(['returns', 7])
            ->and($results['check'])->toBe(['returns', true])
            ->and($results['guest'])->toBe(['returns', false]);
    });

    it('finds the user after TokenRequestMiddleware finished', function (): void {
        $project = tokenGuardProject(modules: [
            'early' => [
                'sequence' => ['before' => ['marko/authentication-token']],
                'globalMiddleware' => ['EarlyMiddleware'],
                'classes' => ['EarlyMiddleware' => tokenGuardProbeMiddleware(afterNext: true)],
            ],
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        tokenGuardIssue($this->app, 'secret');

        $results = TestClient::forApplication($this->app)
            ->withHeader('Authorization', 'Bearer secret')
            ->get('/probe')
            ->json();

        expect($results['user'])->toBe(['returns', 7])
            ->and($results['id'])->toBe(['returns', 7])
            ->and($results['check'])->toBe(['returns', true])
            ->and($results['guest'])->toBe(['returns', false]);
    });

    it('uses the headers that an earlier middleware changed', function (): void {
        $project = tokenGuardProject(modules: [
            'early' => [
                'sequence' => ['before' => ['marko/authentication-token']],
                'globalMiddleware' => ['EarlyMiddleware'],
                'classes' => ['EarlyMiddleware' => <<<'PHP'
                    use Marko\Routing\Http\Request;
                    use Marko\Routing\Http\Response;
                    use Marko\Routing\Middleware\MiddlewareInterface;

                    readonly class EarlyMiddleware implements MiddlewareInterface
                    {
                        public function handle(
                            Request $request,
                            callable $next,
                        ): Response {
                            return $next(new Request(server: [
                                'REMOTE_ADDR' => $request->ip(),
                                'HTTP_AUTHORIZATION' => 'Bearer secret',
                            ]));
                        }
                    }
                    PHP],
            ],
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        tokenGuardIssue($this->app, 'secret');

        $results = TestClient::forApplication($this->app)->get('/probe')->json();

        expect($results['user'])->toBe(['returns', 7])
            ->and($results['check'])->toBe(['returns', true]);
    });

    it(
        'dispatches one failure event when a bad token is asked for before, inside and after TokenRequestMiddleware',
        function (): void {
            $project = tokenGuardProject(modules: [
                'early' => [
                    'sequence' => ['before' => ['marko/authentication-token']],
                    'globalMiddleware' => ['EarlyMiddleware'],
                    'classes' => ['EarlyMiddleware' => <<<'PHP'
                        use Marko\Authentication\AuthManager;
                        use Marko\Routing\Http\Request;
                        use Marko\Routing\Http\Response;
                        use Marko\Routing\Middleware\MiddlewareInterface;
                        use __NS__\Shop\GuardProbe;

                        readonly class EarlyMiddleware implements MiddlewareInterface
                        {
                            public function __construct(
                                private AuthManager $authManager,
                            ) {}

                            public function handle(
                                Request $request,
                                callable $next,
                            ): Response {
                                GuardProbe::run($this->authManager);
                                $response = $next($request);
                                GuardProbe::run($this->authManager);

                                return $response;
                            }
                        }
                        PHP],
                ],
            ]);
            $this->base = $project['base'];
            $this->app = Application::boot($this->base);

            TestClient::forApplication($this->app)
                ->withHeader('Authorization', 'Bearer unknown')
                ->get('/probe');

            expect(tokenGuardFailures($project))->toBe(['Invalid']);
        },
    );

    it('dispatches a failure event again for the next request', function (): void {
        $project = tokenGuardProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $client = TestClient::forApplication($this->app)->withHeader('Authorization', 'Bearer unknown');

        $client->get('/probe');
        $client->get('/probe');

        expect(tokenGuardFailures($project))->toBe(['Invalid', 'Invalid']);
    });

    it('still treats a request without a token as a guest', function (): void {
        $project = tokenGuardProject();
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $results = TestClient::forApplication($this->app)->get('/probe')->json();

        expect($results['user'])->toBe(['returns', null])
            ->and($results['id'])->toBe(['returns', null])
            ->and($results['check'])->toBe(['returns', false])
            ->and($results['guest'])->toBe(['returns', true])
            ->and(tokenGuardFailures($project))->toBeEmpty();
    });

    it('gives the same answers as the session guard outside a request', function (): void {
        $project = tokenGuardProject(withSession: true);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $authManager = $this->app->container->get(AuthManager::class);
        $answer = function (string $guardName, string $method) use ($authManager): array {
            try {
                return ['returns', $authManager->guard($guardName)->$method()];
            } catch (AuthException $exception) {
                return ['throws', $exception::class, str_contains(
                    $exception->getMessage(),
                    'no HTTP request is being handled',
                )];
            }
        };

        foreach (['user', 'id', 'check', 'guest'] as $method) {
            expect($answer('api', $method))->toBe($answer('web', $method));
        }

        expect($answer('api', 'user'))->toBe(['throws', AuthException::class, true])
            ->and($answer('api', 'check'))->toBe(['returns', false])
            ->and($answer('api', 'guest'))->toBe(['returns', true]);
    });

    it('makes the Gate throw outside a request instead of deciding as for a guest', function (): void {
        $project = tokenGuardProject(withAuthorization: true);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $gate = $this->app->container->get(GateInterface::class);
        $gate->define('open-to-everyone', fn (): bool => true);

        expect(fn () => $gate->allows('open-to-everyone'))
            ->toThrow(AuthException::class, 'no HTTP request is being handled')
            ->and(fn () => $gate->denies('open-to-everyone'))
            ->toThrow(AuthException::class, 'no HTTP request is being handled')
            ->and(fn () => $gate->authorize('open-to-everyone'))
            ->toThrow(AuthException::class, 'no HTTP request is being handled');
    });

    it('finds the user while a streamed response is sent', function (): void {
        $project = tokenGuardProject([
            'StreamController' => <<<'PHP'
                use Marko\Authentication\AuthManager;
                use Marko\Routing\Attributes\Get;
                use Marko\Routing\Http\OutputStreamer;
                use Marko\Routing\Http\StreamedResponse;

                readonly class StreamController
                {
                    public function __construct(
                        private AuthManager $authManager,
                    ) {}

                    #[Get('/stream')]
                    public function stream(): StreamedResponse
                    {
                        $authManager = $this->authManager;

                        return new StreamedResponse(
                            function (OutputStreamer $outputStreamer) use ($authManager): void {
                                $outputStreamer->write(json_encode(GuardProbe::run($authManager)));
                            },
                        );
                    }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        tokenGuardIssue($this->app, 'secret');

        $results = TestClient::forApplication($this->app)
            ->withHeader('Authorization', 'Bearer secret')
            ->get('/stream')
            ->json();

        expect($results['user'])->toBe(['returns', 7])
            ->and($results['id'])->toBe(['returns', 7])
            ->and($results['check'])->toBe(['returns', true])
            ->and($results['guest'])->toBe(['returns', false]);
    });

    it('finds the user on a 404 page', function (): void {
        $project = tokenGuardProject(modules: [
            'early' => [
                'globalMiddleware' => ['EarlyMiddleware'],
                'classes' => ['EarlyMiddleware' => tokenGuardProbeMiddleware('#[RunsOnUnmatched]')],
            ],
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        tokenGuardIssue($this->app, 'secret');

        $results = TestClient::forApplication($this->app)
            ->withHeader('Authorization', 'Bearer secret')
            ->get('/no-such-route')
            ->json();

        expect($results['user'])->toBe(['returns', 7])
            ->and($results['id'])->toBe(['returns', 7])
            ->and($results['check'])->toBe(['returns', true])
            ->and($results['guest'])->toBe(['returns', false]);
    });
});
