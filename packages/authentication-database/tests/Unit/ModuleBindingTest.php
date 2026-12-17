<?php

declare(strict_types=1);

use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\CookieJarInterface;
use Marko\Authentication\Contracts\LoginThrottleInterface;
use Marko\Authentication\Contracts\PasswordResetTokenRepositoryInterface;
use Marko\Authentication\Contracts\UserProviderInterface;
use Marko\Authentication\Database\Repository\DatabasePasswordResetTokenRepository;
use Marko\Authentication\Database\Tests\Fixtures\ConnectionUserProvider;
use Marko\Authentication\Database\Tests\Fixtures\LaggingReplicaConnection;
use Marko\Authentication\Database\Tests\Fixtures\SqlitePasswordResetTokenConnection;
use Marko\Authentication\Throttle\NullLoginThrottle;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Session\Contracts\SessionInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeCookieJar;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeSession;
use Psr\Clock\ClockInterface;

/**
 * Register the real module.php files the way the application does: every module first, then every fallback.
 *
 * @param list<ModuleManifest> $extraModules
 */
function registerRealAuthenticationModules(
    Container $container,
    array $extraModules = [],
): void {
    $modules = $extraModules;

    foreach (['authentication', 'authentication-database'] as $package) {
        $config = require dirname(__DIR__, 3) . '/' . $package . '/module.php';
        $modules[] = new ModuleManifest(
            name: 'marko/' . $package,
            version: '1.0.0',
            bindings: $config['bindings'] ?? [],
            singletons: $config['singletons'] ?? [],
            arguments: $config['arguments'] ?? [],
            source: 'vendor',
            fallbacks: $config['fallbacks'] ?? [],
        );
    }

    $registry = new BindingRegistry($container);

    foreach ($modules as $module) {
        $registry->registerModule($module);
    }

    foreach ($modules as $module) {
        $registry->registerFallbacks($module);
    }
}

it('stores reset tokens in the database once marko/authentication-database is installed', function (): void {
    $connection = new SqlitePasswordResetTokenConnection();
    $container = new Container();
    $container->instance(ConnectionInterface::class, $connection);
    $container->instance(
        QueryBuilderFactoryInterface::class,
        new PgSqlQueryBuilderFactory($connection, new Container()),
    );
    $container->instance(DatabaseTimezoneConfig::class, DatabaseTimezoneConfig::fromName('UTC'));
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'authentication.password_reset.provider' => 'users',
    ]));

    registerRealAuthenticationModules($container);

    $repository = $container->get(PasswordResetTokenRepositoryInterface::class);
    $repository->store(7, 'hash', new DateTimeImmutable('2026-10-06 12:00:00 UTC'));

    expect($repository)->toBeInstanceOf(DatabasePasswordResetTokenRepository::class)
        ->and($connection->rows())->toHaveCount(1);
});

it('lets an app module bind its own reset token repository over both', function (): void {
    $own = $this->createStub(PasswordResetTokenRepositoryInterface::class);
    $container = new Container();

    registerRealAuthenticationModules($container, [
        new ModuleManifest(
            name: 'app/accounts',
            version: '1.0.0',
            bindings: [PasswordResetTokenRepositoryInterface::class => fn (): PasswordResetTokenRepositoryInterface => $own],
            source: 'app',
        ),
    ]);

    expect($container->get(PasswordResetTokenRepositoryInterface::class))->toBe($own);
});

it('loads the session user from the primary through the module wiring', function (): void {
    $lagging = new LaggingReplicaConnection(
        new SqlitePasswordResetTokenConnection(),
        new SqlitePasswordResetTokenConnection(),
    );

    foreach ([[$lagging->primary, 'v2'], [$lagging->replica, 'v1']] as [$database, $version]) {
        $database->execute(
            'CREATE TABLE users (id INTEGER PRIMARY KEY, session_version TEXT NOT NULL, '
            . 'remember_token TEXT, remember_token_expires_at TEXT)',
        );
        $database->execute('INSERT INTO users (id, session_version) VALUES (?, ?)', [1, $version]);
    }

    $session = new FakeSession();
    $session->start();
    $session->set('auth_web_user_id', 1);
    $session->set('auth_web_session_version', 'v1');

    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ObjectFactoryInterface::class, $container);
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository([
        new ModuleManifest(name: 'marko/authentication', version: '1.0.0'),
        new ModuleManifest(name: 'marko/authentication-database', version: '1.0.0'),
    ]));
    $container->instance(ConnectionInterface::class, $lagging);
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'authentication.default.guard' => 'web',
        'authentication.remember.cookie.prefix' => 'remember_',
        'authentication.remember.lifetime' => 43200,
        'authentication.guards' => ['web' => ['driver' => 'session']],
    ]));
    $container->instance(SessionInterface::class, $session);
    $container->instance(UserProviderInterface::class, new ConnectionUserProvider($lagging));
    $container->instance(EventDispatcherInterface::class, new FakeEventDispatcher());
    $container->instance(CookieJarInterface::class, new FakeCookieJar());
    $container->instance(ClockInterface::class, new FakeClock());
    $container->instance(LoginThrottleInterface::class, new NullLoginThrottle());

    $module = require dirname(__DIR__, 3) . '/authentication/module.php';
    new BindingRegistry($container)->registerModule(new ModuleManifest(
        name: 'marko/authentication',
        version: '1.0.0',
        bindings: $module['bindings'],
        singletons: $module['singletons'],
        arguments: $module['arguments'],
    ));

    expect($container->get(AuthManager::class)->guard()->user())->toBeNull();
});
