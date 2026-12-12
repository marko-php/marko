<?php

declare(strict_types=1);

use Marko\Authentication\AuthenticatableInterface;
use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Contracts\CookieJarInterface;
use Marko\Authentication\Contracts\EmailVerifierInterface;
use Marko\Authentication\Contracts\GuardInterface;
use Marko\Authentication\Contracts\IntendedUrlInterface;
use Marko\Authentication\Contracts\LoginChallengeInterface;
use Marko\Authentication\Contracts\LoginThrottleInterface;
use Marko\Authentication\Contracts\PasswordConfirmationInterface;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Authentication\Contracts\PasswordResetBrokerInterface;
use Marko\Authentication\Contracts\PasswordResetTokenRepositoryInterface;
use Marko\Authentication\Contracts\PasswordVerifierInterface;
use Marko\Authentication\Contracts\PrimaryReadScopeInterface;
use Marko\Authentication\Contracts\RememberTokenStorageInterface;
use Marko\Authentication\Contracts\ResetLinkNotifierInterface;
use Marko\Authentication\Contracts\UserPersisterInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Contracts\VerificationNotifierInterface;
use Marko\Authentication\EmailVerification\EmailVerifier;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Guard\GuardDriverRegistry;
use Marko\Authentication\Hashing\BcryptPasswordHasher;
use Marko\Authentication\Hashing\HashManagerPasswordHasher;
use Marko\Authentication\Hashing\PasswordVerifier;
use Marko\Authentication\Http\IntendedUrl;
use Marko\Authentication\Middleware\AuthMiddleware;
use Marko\Authentication\PasswordConfirmation\PasswordConfirmation;
use Marko\Authentication\PasswordReset\CachePasswordResetTokenRepository;
use Marko\Authentication\PasswordReset\PasswordResetBroker;
use Marko\Authentication\PasswordReset\ResetStatus;
use Marko\Authentication\Tests\Fixtures\EmailUserProvider;
use Marko\Authentication\Tests\Fixtures\InMemoryPasswordResetTokenRepository;
use Marko\Authentication\Tests\Fixtures\RecordingPrimaryReadScope;
use Marko\Authentication\Tests\Fixtures\RecordingResetLinkNotifier;
use Marko\Authentication\Tests\Fixtures\ResettableUser;
use Marko\Authentication\Throttle\NullLoginThrottle;
use Marko\Authentication\Token\RememberTokenManager;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\RateLimiter\Contracts\RateLimiterInterface;
use Marko\Session\Contracts\SessionInterface;
use Marko\Session\Exceptions\NoDriverException;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeSession;
use Marko\Testing\Fake\FakeUserPersister;
use Marko\Testing\Fake\FakeUserProvider;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * Register a module.php array's bindings, singletons and arguments the way the application does.
 *
 * @param array<string, mixed> $config
 */
function registerAuthenticationModule(
    Container $container,
    array $config,
): void {
    new BindingRegistry($container)->registerModule(new ModuleManifest(
        name: 'marko/authentication',
        version: '1.0.0',
        bindings: $config['bindings'],
        singletons: $config['singletons'],
        arguments: $config['arguments'] ?? [],
    ));
}

/**
 * A container holding the authentication module's wiring plus the services AuthManager needs.
 */
function authManagerContainer(
    bool $sessionDriver = true,
): Container {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ObjectFactoryInterface::class, $container);
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'authentication.default.guard' => 'web',
        'authentication.remember.cookie.prefix' => 'remember_',
        'authentication.remember.lifetime' => 43200,
        'authentication.guards' => ['web' => ['driver' => 'session']],
        'authentication.redirects.login' => '/login',
        'authentication.redirects.home' => '/',
    ]));
    if ($sessionDriver) {
        $container->instance(SessionInterface::class, new FakeSession());
    }
    $container->instance(UserProviderInterface::class, new FakeUserProvider([]));
    $container->instance(EventDispatcherInterface::class, new FakeEventDispatcher());
    $container->instance(CookieJarInterface::class, new FakeCookieJar());
    $container->instance(ClockInterface::class, new FakeClock());
    $container->instance(LoginThrottleInterface::class, new NullLoginThrottle());
    registerAuthenticationModule($container, require dirname(__DIR__, 2) . '/module.php');

    return $container;
}

/**
 * A container holding the authentication module's wiring and a bcrypt cost of 5.
 */
function bcryptHasherContainer(): Container
{
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'authentication.password.bcrypt.cost' => 5,
    ]));
    registerAuthenticationModule($container, require dirname(__DIR__, 2) . '/module.php');

    return $container;
}

it('has enabled set to true', function () {
    $modulePath = dirname(__DIR__, 2) . '/module.php';

    expect(file_exists($modulePath))->toBeTrue();

    $config = require $modulePath;

    expect($config)->toBeArray();
});

it('has bindings array', function () {
    $modulePath = dirname(__DIR__, 2) . '/module.php';
    $config = require $modulePath;

    expect($config)->toHaveKey('bindings')
        ->and($config['bindings'])->toBeArray();
});

it('binds PasswordHasherInterface with a factory', function () {
    $modulePath = dirname(__DIR__, 2) . '/module.php';
    $config = require $modulePath;

    expect($config['bindings'])->toHaveKey(PasswordHasherInterface::class)
        ->and($config['bindings'][PasswordHasherInterface::class])->toBeInstanceOf(Closure::class);
});

it('binds GuardInterface with factory', function () {
    $modulePath = dirname(__DIR__, 2) . '/module.php';
    $config = require $modulePath;

    expect($config['bindings'])->toHaveKey(GuardInterface::class)
        ->and($config['bindings'][GuardInterface::class])->toBeInstanceOf(Closure::class);
});

it('creates password hasher with config cost', function () {
    $container = bcryptHasherContainer();

    $result = $container->get(PasswordHasherInterface::class);

    expect($result)->toBeInstanceOf(BcryptPasswordHasher::class)
        ->and($result->hash('secret'))->toStartWith('$2y$05$');
});

it('creates the bcrypt password hasher when marko/hashing is not loaded', function () {
    $container = bcryptHasherContainer();
    $container->instance(
        ModuleRepositoryInterface::class,
        new ModuleRepository([new ModuleManifest(name: 'marko/session', version: '1.0.0')]),
    );

    $result = $container->get(PasswordHasherInterface::class);

    expect($result)->toBeInstanceOf(BcryptPasswordHasher::class)
        ->and($result->hash('secret'))->toStartWith('$2y$05$');
});

it('delegates password hashing to marko/hashing when that module is loaded', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';
    $binding = $config['bindings'][PasswordHasherInterface::class];

    $hashingHasher = $this->createStub(HashManagerPasswordHasher::class);
    $modules = new ModuleRepository([
        new ModuleManifest(name: 'marko/authentication', version: '1.0.0'),
        new ModuleManifest(name: 'marko/hashing', version: '1.0.0'),
    ]);

    $container = $this->createStub(ContainerInterface::class);
    $container->method('has')->willReturn(true);
    $container->method('get')->willReturnCallback(
        fn (string $id): object => match ($id) {
            ModuleRepositoryInterface::class => $modules,
            HashManagerPasswordHasher::class => $hashingHasher,
        },
    );

    expect($binding($container))->toBe($hashingHasher);
});

it('declares only the lifetime argument for RememberTokenManager', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';

    expect($config['bindings'])->not->toHaveKey(RememberTokenManager::class)
        ->and(array_keys($config['arguments'][RememberTokenManager::class]))->toBe(['lifetime']);
});

it('builds RememberTokenManager with the configured remember lifetime', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';

    $authConfig = $this->createStub(AuthConfig::class);
    $authConfig->method('rememberLifetime')->willReturn(Duration::fromMinutes(60));
    $clock = new FakeClock('2026-01-01 12:00:00 UTC');

    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(AuthConfig::class, $authConfig);
    $container->instance(ClockInterface::class, $clock);
    registerAuthenticationModule($container, $config);

    $manager = $container->get(RememberTokenManager::class);
    $createdAt = $clock->now();

    $clock->travel('+60 minutes');
    expect($manager->isExpired($createdAt))->toBeFalse();

    $clock->travel('+1 second');
    expect($manager->isExpired($createdAt))->toBeTrue();
});

it('creates guard via AuthManager', function () {
    $modulePath = dirname(__DIR__, 2) . '/module.php';
    $config = require $modulePath;
    $binding = $config['bindings'][GuardInterface::class];

    $guard = $this->createStub(GuardInterface::class);

    $authManager = $this->createMock(AuthManager::class);
    $authManager->expects($this->once())
        ->method('guard')
        ->willReturn($guard);

    $container = $this->createMock(ContainerInterface::class);
    $container->expects($this->once())
        ->method('get')
        ->with(AuthManager::class)
        ->willReturn($authManager);

    $result = $binding($container);

    expect($result)->toBeInstanceOf(GuardInterface::class);
});

it('registers AuthManager as singleton', function () {
    $modulePath = dirname(__DIR__, 2) . '/module.php';
    $config = require $modulePath;

    expect($config)->toHaveKey('singletons')
        ->and($config['singletons'])->toContain(AuthManager::class);
});

it('registers GuardInterface as singleton', function () {
    $modulePath = dirname(__DIR__, 2) . '/module.php';
    $config = require $modulePath;

    expect($config['singletons'])->toContain(GuardInterface::class);
});

it('registers the guard driver registry as a singleton', function () {
    $modulePath = dirname(__DIR__, 2) . '/module.php';
    $config = require $modulePath;

    expect($config['singletons'])->toContain(GuardDriverRegistry::class);
});

it('binds the password reset broker', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';

    expect($config['bindings'][PasswordResetBrokerInterface::class])->toBe(PasswordResetBroker::class);
});

it('uses the cache token repository when marko/authentication-database is not loaded', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';
    $binding = $config['bindings'][PasswordResetTokenRepositoryInterface::class];

    $cacheRepository = $this->createStub(CachePasswordResetTokenRepository::class);
    $modules = new ModuleRepository([new ModuleManifest(name: 'marko/authentication', version: '1.0.0')]);

    $container = $this->createStub(ContainerInterface::class);
    $container->method('has')->willReturn(true);
    $container->method('get')->willReturnCallback(
        fn (string $id): object => match ($id) {
            ModuleRepositoryInterface::class => $modules,
            CachePasswordResetTokenRepository::class => $cacheRepository,
        },
    );

    expect($binding($container))->toBe($cacheRepository);
});

it('uses the database token repository when marko/authentication-database is loaded', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';
    $binding = $config['bindings'][PasswordResetTokenRepositoryInterface::class];

    $databaseRepository = $this->createStub(PasswordResetTokenRepositoryInterface::class);
    $modules = new ModuleRepository([
        new ModuleManifest(name: 'marko/authentication', version: '1.0.0'),
        new ModuleManifest(name: 'marko/authentication-database', version: '1.0.0'),
    ]);

    $container = $this->createStub(ContainerInterface::class);
    $container->method('has')->willReturn(true);
    $container->method('get')->willReturnCallback(
        fn (string $id): object => match ($id) {
            ModuleRepositoryInterface::class => $modules,
            'Marko\\Authentication\\Database\\Repository\\DatabasePasswordResetTokenRepository' => $databaseRepository,
        },
    );

    expect($binding($container))->toBe($databaseRepository);
});

it('binds the password verifier, password confirmation and intended URL', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';

    expect($config['bindings'][PasswordVerifierInterface::class])->toBe(PasswordVerifier::class)
        ->and($config['bindings'][PasswordConfirmationInterface::class])->toBe(PasswordConfirmation::class)
        ->and($config['bindings'][IntendedUrlInterface::class])->toBe(IntendedUrl::class);
});

it('binds the email verifier', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';

    expect($config['bindings'][EmailVerifierInterface::class])->toBe(EmailVerifier::class);
});

it(
    'ships no default UserPersisterInterface, ResetLinkNotifierInterface or VerificationNotifierInterface binding',
    function () {
        $config = require dirname(__DIR__, 2) . '/module.php';

        expect($config['bindings'])->not->toHaveKey(UserPersisterInterface::class)
            ->and($config['bindings'])->not->toHaveKey(ResetLinkNotifierInterface::class)
            ->and($config['bindings'])->not->toHaveKey(VerificationNotifierInterface::class);
    },
);

it('declares only the session, rememberTokenStorage and primaryReadScope arguments for AuthManager', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';

    expect($config['bindings'])->not->toHaveKey(AuthManager::class)
        ->and(array_keys($config['arguments'][AuthManager::class]))->toBe(
            ['session', 'rememberTokenStorage', 'primaryReadScope'],
        );
});

it(
    'throws the "no session driver installed" exception when a session guard is requested without a session driver',
    function () {
        $manager = authManagerContainer(sessionDriver: false)->get(AuthManager::class);

        expect(fn () => $manager->guard('web'))
            ->toThrow(NoDriverException::class, 'No session driver installed.');
    },
);

it('still passes the bound session to session guards', function () {
    $container = authManagerContainer();
    $container->instance(UserProviderInterface::class, new FakeUserProvider([1 => new FakeAuthenticatable()]));
    $session = $container->get(SessionInterface::class);
    $session->start();
    $session->set('auth_web_user_id', 1);

    $user = $container->get(AuthManager::class)->guard('web')->user();

    expect($user)->toBeInstanceOf(FakeAuthenticatable::class)
        ->and($user->getAuthIdentifier())->toBe(1);
});

it('resets a password through PasswordResetBroker without a session driver', function () {
    $container = authManagerContainer(sessionDriver: false);
    $user = new ResettableUser(id: 1, email: 'ada@example.com');
    $tokens = new InMemoryPasswordResetTokenRepository();
    $tokens->store(1, hash('sha256', 'reset-token'), $container->get(ClockInterface::class)->now());
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'authentication.default.guard' => 'web',
        'authentication.remember.cookie.prefix' => 'remember_',
        'authentication.remember.lifetime' => 43200,
        'authentication.guards' => ['web' => ['driver' => 'session', 'provider' => 'users']],
        'authentication.password_reset.provider' => 'users',
        'authentication.password_reset.expire_seconds' => 3600,
    ]));
    $container->instance(UserProviderInterface::class, new EmailUserProvider(['ada@example.com' => $user]));
    $container->instance(UserPersisterInterface::class, new FakeUserPersister());
    $container->instance(ResetLinkNotifierInterface::class, new RecordingResetLinkNotifier());
    $container->instance(PasswordResetTokenRepositoryInterface::class, $tokens);
    $container->instance(PasswordHasherInterface::class, new BcryptPasswordHasher(cost: 4));
    $container->instance(RateLimiterInterface::class, $this->createStub(RateLimiterInterface::class));

    $status = $container->get(PasswordResetBrokerInterface::class)
        ->reset(['email' => 'ada@example.com'], 'reset-token', 'new-secret-password');

    expect($status)->toBe(ResetStatus::PasswordReset)
        ->and($user->getAuthPassword())->not->toBe('old-hash');
});

/**
 * The primaryReadScope argument of AuthManager, resolved against a container with the given modules installed.
 *
 * @param list<string> $modules module names installed besides marko/authentication
 * @param array<string, mixed> $config flat config values; null leaves ConfigRepositoryInterface unbound
 */
function primaryReadScopeArgument(
    array $modules,
    ?array $config = null,
    ?PrimaryReadScopeInterface $bound = null,
): ?PrimaryReadScopeInterface {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository(array_map(
        fn (string $name): ModuleManifest => new ModuleManifest(name: $name, version: '1.0.0'),
        ['marko/authentication', ...$modules],
    )));

    if ($config !== null) {
        $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository($config));
    }

    if ($bound !== null) {
        $container->instance(PrimaryReadScopeInterface::class, $bound);
    }

    $argument = (require dirname(__DIR__, 2) . '/module.php')['arguments'][AuthManager::class]['primaryReadScope'];

    return $argument($container);
}

it('supplies no primary read scope when no read/write database needs one', function (
    array $modules,
    ?array $config,
): void {
    expect(primaryReadScopeArgument($modules, $config))->toBeNull();
})->with([
    'nothing installed' => [[], null],
    'database-readwrite installed without the readwrite driver' => [
        ['marko/database-readwrite'],
        ['database.driver' => 'mysql'],
    ],
]);

it(
    'throws an AuthException naming marko/authentication-database when the database driver is readwrite without it',
    function (): void {
        expect(fn () => primaryReadScopeArgument(
            ['marko/database-readwrite'],
            ['database.driver' => 'readwrite'],
        ))->toThrow(AuthException::class, 'composer require marko/authentication-database');
    },
);

it('supplies an app-bound primary read scope', function (
    array $modules,
    ?array $config,
): void {
    $bound = new RecordingPrimaryReadScope();

    expect(primaryReadScopeArgument($modules, $config, $bound))->toBe($bound);
})->with([
    'with marko/authentication-database loaded' => [['marko/authentication-database'], null],
    'on readwrite without marko/authentication-database' => [
        ['marko/database-readwrite'],
        ['database.driver' => 'readwrite'],
    ],
]);

it('passes the AuthManager to PasswordResetBroker when a session driver is bound', function () {
    $container = authManagerContainer();
    $argument = (require dirname(__DIR__, 2) . '/module.php')['arguments'][PasswordResetBroker::class]['authManager'];

    expect($argument($container))->toBe($container->get(AuthManager::class));
});

it('passes no AuthManager to PasswordResetBroker when no session driver is bound', function () {
    $argument = (require dirname(__DIR__, 2) . '/module.php')['arguments'][PasswordResetBroker::class]['authManager'];

    expect($argument(new Container()))->toBeNull();
});

it('builds AuthManager without remember token storage when none is bound', function () {
    $container = authManagerContainer();

    $storage = new ReflectionProperty(AuthManager::class, 'rememberTokenStorage');

    expect($storage->getValue($container->get(AuthManager::class)))->toBeNull();
});

it('builds AuthManager with the bound remember token storage', function () {
    $container = authManagerContainer();
    $bound = $this->createStub(RememberTokenStorageInterface::class);
    $container->instance(RememberTokenStorageInterface::class, $bound);

    $storage = new ReflectionProperty(AuthManager::class, 'rememberTokenStorage');

    expect($storage->getValue($container->get(AuthManager::class)))->toBe($bound);
});

it('gives AuthMiddleware the intended URL service when a session driver is bound', function () {
    $container = authManagerContainer();

    $intendedUrl = new ReflectionProperty(AuthMiddleware::class, 'intendedUrl');

    expect($intendedUrl->getValue($container->get(AuthMiddleware::class)))->toBeInstanceOf(IntendedUrl::class);
});

it('builds AuthMiddleware without an intended URL service when no session driver is bound', function () {
    $container = authManagerContainer(sessionDriver: false);

    $intendedUrl = new ReflectionProperty(AuthMiddleware::class, 'intendedUrl');

    expect($intendedUrl->getValue($container->get(AuthMiddleware::class)))->toBeNull();
});

it('builds AuthManager with a LoginChallengeResolver so guards get their configured challenges', function () {
    $config = require dirname(__DIR__, 2) . '/module.php';
    $session = new FakeSession();
    $session->start();

    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ObjectFactoryInterface::class, $container);
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'authentication.default.guard' => 'web',
        'authentication.remember.cookie.prefix' => 'remember_',
        'authentication.guards' => [
            'web' => ['driver' => 'session', 'challenges' => [ModuleBindingsTestChallenge::class]],
        ],
    ]));
    $container->instance(SessionInterface::class, $session);
    $container->instance(UserProviderInterface::class, new FakeUserProvider([1 => new FakeAuthenticatable(id: 1)]));
    $container->instance(EventDispatcherInterface::class, new FakeEventDispatcher());
    $container->instance(CookieJarInterface::class, new FakeCookieJar());
    $container->instance(RememberTokenManager::class, new RememberTokenManager(new FakeClock()));
    $container->instance(LoginThrottleInterface::class, new NullLoginThrottle());

    registerAuthenticationModule($container, $config);

    $guard = $container->get(AuthManager::class)->guard('web');

    expect($guard->attempt(['email' => 'ada@example.com']))->toBeFalse()
        ->and($guard->pendingChallengeName())->toBe('module_test');
});

class ModuleBindingsTestChallenge implements LoginChallengeInterface
{
    public function requiresChallenge(
        AuthenticatableInterface $user,
    ): bool {
        return true;
    }

    public function getName(): string
    {
        return 'module_test';
    }
}
