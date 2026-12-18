<?php

declare(strict_types=1);

namespace Marko\PubSub\PgSql\Tests;

use Marko\Config\ConfigRepository;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\Container;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\PgSql\Driver\PgSqlPublisher;
use Marko\PubSub\PgSql\Driver\PgSqlSubscriber;
use Marko\PubSub\PgSql\PgSqlPubSubConnection;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * @param array<string, mixed> $overrides
 * @param list<string> $without Config keys to leave out
 */
function createPubSubPgSqlContainer(
    array $overrides = [],
    array $without = [],
): Container {
    $config = [
        'pubsub-pgsql.host' => 'db.internal',
        'pubsub-pgsql.port' => 5433,
        'pubsub-pgsql.user' => 'app',
        'pubsub-pgsql.password' => 'secret',
        'pubsub-pgsql.database' => 'app',
        'pubsub-pgsql.sslmode' => 'verify-full',
        ...$overrides,
    ];

    foreach ($without as $key) {
        unset($config[$key]);
    }

    $container = new Container();
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository($config));

    $module = require dirname(__DIR__) . '/module.php';

    foreach ($module['bindings'] as $id => $implementation) {
        $container->bind($id, $implementation);
    }

    foreach ($module['arguments'] ?? [] as $class => $arguments) {
        $container->setArguments($class, $arguments);
    }

    return $container;
}

/**
 * Loads the shipped config file with no PUBSUB_PGSQL_* variable set, then restores the environment.
 *
 * @return array<string, mixed>
 */
function loadShippedPubSubPgSqlConfig(): array
{
    $names = [
        'PUBSUB_PGSQL_HOST',
        'PUBSUB_PGSQL_PORT',
        'PUBSUB_PGSQL_USER',
        'PUBSUB_PGSQL_PASSWORD',
        'PUBSUB_PGSQL_DATABASE',
        'PUBSUB_PGSQL_SSLMODE',
    ];
    $savedEnv = [];
    $savedGetenv = [];

    foreach ($names as $name) {
        if (array_key_exists($name, $_ENV)) {
            $savedEnv[$name] = $_ENV[$name];
        }

        $savedGetenv[$name] = getenv($name);
        unset($_ENV[$name]);
        putenv($name);
    }

    try {
        return require dirname(__DIR__) . '/config/pubsub-pgsql.php';
    } finally {
        foreach ($names as $name) {
            if (array_key_exists($name, $savedEnv)) {
                $_ENV[$name] = $savedEnv[$name];
            }

            if ($savedGetenv[$name] !== false) {
                putenv($name . '=' . $savedGetenv[$name]);
            }
        }
    }
}

describe('pubsub-pgsql module bindings', function (): void {
    it(
        'resolves the connection, publisher and subscriber from the shipped config when no credentials are set',
        function (): void {
            $container = createPubSubPgSqlContainer();
            $container->instance(
                ConfigRepositoryInterface::class,
                new ConfigRepository([
                    'pubsub' => ['driver' => 'pgsql', 'prefix' => 'marko_'],
                    'pubsub-pgsql' => loadShippedPubSubPgSqlConfig(),
                ]),
            );

            $connection = $container->get(PgSqlPubSubConnection::class);

            expect($connection->user)->toBeNull()
                ->and($connection->password)->toBeNull()
                ->and($connection->database)->toBeNull()
                ->and($container->get(PublisherInterface::class))->toBeInstanceOf(PgSqlPublisher::class)
                ->and($container->get(SubscriberInterface::class))->toBeInstanceOf(PgSqlSubscriber::class);
        },
    );

    it('passes null when the user, password or database is null', function (string $key, string $property): void {
        $connection = createPubSubPgSqlContainer(overrides: [$key => null])
            ->get(PgSqlPubSubConnection::class);

        expect($connection->$property)->toBeNull();
    })->with([
        'user' => ['pubsub-pgsql.user', 'user'],
        'password' => ['pubsub-pgsql.password', 'password'],
        'database' => ['pubsub-pgsql.database', 'database'],
    ]);

    it('treats an empty user, password or database as null', function (string $key, string $property): void {
        $connection = createPubSubPgSqlContainer(overrides: [$key => ''])
            ->get(PgSqlPubSubConnection::class);

        expect($connection->$property)->toBeNull();
    })->with([
        'user' => ['pubsub-pgsql.user', 'user'],
        'password' => ['pubsub-pgsql.password', 'password'],
        'database' => ['pubsub-pgsql.database', 'database'],
    ]);

    it('passes configured credentials through unchanged', function (): void {
        $connection = createPubSubPgSqlContainer(overrides: ['pubsub-pgsql.password' => '0'])
            ->get(PgSqlPubSubConnection::class);

        expect($connection->user)->toBe('app')
            ->and($connection->password)->toBe('0')
            ->and($connection->database)->toBe('app');
    });

    it('fails loudly when pubsub-pgsql.user is missing from config', function (): void {
        $container = createPubSubPgSqlContainer(without: ['pubsub-pgsql.user']);

        expect(fn () => $container->get(PgSqlPubSubConnection::class))
            ->toThrow(ConfigNotFoundException::class);
    });

    it('passes pubsub-pgsql.sslmode to the connection', function (): void {
        $connection = createPubSubPgSqlContainer()->get(PgSqlPubSubConnection::class);

        expect($connection->sslMode)->toBe('verify-full');
    });

    it('treats a null or empty pubsub-pgsql.sslmode as the libpq default', function (): void {
        $null = createPubSubPgSqlContainer(overrides: ['pubsub-pgsql.sslmode' => null])
            ->get(PgSqlPubSubConnection::class);
        $empty = createPubSubPgSqlContainer(overrides: ['pubsub-pgsql.sslmode' => ''])
            ->get(PgSqlPubSubConnection::class);

        expect($null->sslMode)->toBeNull()
            ->and($empty->sslMode)->toBeNull();
    });

    it('fails loudly when pubsub-pgsql.sslmode is missing from config', function (): void {
        $container = createPubSubPgSqlContainer(without: ['pubsub-pgsql.sslmode']);

        expect(fn () => $container->get(PgSqlPubSubConnection::class))
            ->toThrow(ConfigNotFoundException::class);
    });

    it('fails loudly on an unknown pubsub-pgsql.sslmode', function (): void {
        $container = createPubSubPgSqlContainer(overrides: ['pubsub-pgsql.sslmode' => 'on']);

        expect(fn () => $container->get(PgSqlPubSubConnection::class))
            ->toThrow(PubSubException::class, 'pubsub-pgsql.sslmode');
    });
});
