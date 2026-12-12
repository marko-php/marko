<?php

declare(strict_types=1);

namespace Marko\PubSub\PgSql\Tests\Integration;

use function Amp\async;

use Amp\TimeoutCancellation;
use Marko\Core\Application;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\PgSql\Driver\PgSqlPublisher;
use Marko\PubSub\PgSql\Driver\PgSqlSubscriber;
use Marko\PubSub\PgSql\PgSqlPubSubConnection;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\PubSubConfig;
use Marko\PubSub\SubscriberInterface;
use RuntimeException;
use Throwable;
use Time\Duration;

/*
 * These tests boot an app against a real Postgres (the integration-services group). They are skipped, with
 * the reason, unless MARKO_TEST_PGSQL_HOST is set and the server answers; with MARKO_INTEGRATION_REQUIRED
 * set (CI) an unusable server is a failure.
 *
 *   docker compose -f tests/Integration/compose.yml up -d --wait
 *   MARKO_TEST_PGSQL_HOST=127.0.0.1 MARKO_TEST_PGSQL_USERNAME=marko MARKO_TEST_PGSQL_PASSWORD=marko \
 *   ./vendor/bin/pest -c phpunit.xml --group=integration-services packages/pubsub-pgsql/tests/Integration
 */

pest()->group('integration-services');

class ConnectLiveCountingConnection extends PgSqlPubSubConnection
{
    public int $checks = 0;

    protected function assertServerAccepts(): void
    {
        $this->checks++;

        parent::assertServerAccepts();
    }
}

/**
 * Null when the server is usable, otherwise why the test is skipped.
 *
 * @throws RuntimeException When MARKO_INTEGRATION_REQUIRED is set and the server is unusable
 */
function connectLiveSkipReason(): ?string
{
    $host = (string) getenv('MARKO_TEST_PGSQL_HOST');
    $port = (int) (getenv('MARKO_TEST_PGSQL_PORT') ?: 5432);
    $reason = null;

    if ($host === '') {
        $reason = 'MARKO_TEST_PGSQL_HOST is not set. Start Postgres with `docker compose -f tests/Integration/compose.yml up -d` and run with MARKO_TEST_PGSQL_HOST=127.0.0.1 MARKO_TEST_PGSQL_USERNAME=marko MARKO_TEST_PGSQL_PASSWORD=marko.';
    } elseif (!extension_loaded('pgsql')) {
        $reason = 'The unreachable and rejected server checks need ext-pgsql, and it is not loaded.';
    } else {
        set_error_handler(static fn (): bool => true);

        try {
            $socket = fsockopen($host, $port, $errorCode, $errorMessage, 1.0);
        } finally {
            restore_error_handler();
        }

        if ($socket === false) {
            $reason = "Postgres is not reachable at $host:$port ($errorMessage).";
        } else {
            fclose($socket);
        }
    }

    $required = in_array(strtolower((string) getenv('MARKO_INTEGRATION_REQUIRED')), ['1', 'true', 'yes'], true);

    if (
        $reason !== null
        && $required
    ) {
        throw new RuntimeException("MARKO_INTEGRATION_REQUIRED is set but Postgres is unusable: $reason");
    }

    return $reason;
}

/**
 * A project whose vendor/marko/* link to this monorepo, so the real module.php files run, configured
 * for the test server with the given password and a random channel prefix.
 */
function connectLiveProject(
    string $password,
    string $prefix,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-pubsub-pgsql-live-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['core', 'config', 'pubsub', 'pubsub-pgsql'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $settings = var_export([
        'host' => (string) getenv('MARKO_TEST_PGSQL_HOST'),
        'port' => (int) (getenv('MARKO_TEST_PGSQL_PORT') ?: 5432),
        'user' => getenv('MARKO_TEST_PGSQL_USERNAME') ?: 'postgres',
        'password' => $password,
        'database' => getenv('MARKO_TEST_PGSQL_DATABASE') ?: 'marko_test',
        'sslmode' => null,
    ], true);

    file_put_contents("$base/config/pubsub-pgsql.php", "<?php\n\nreturn $settings;\n");
    file_put_contents(
        "$base/config/pubsub.php",
        "<?php\n\nreturn " . var_export(['driver' => 'pgsql', 'prefix' => $prefix], true) . ";\n",
    );

    return $base;
}

/**
 * Delete a project built by connectLiveProject(). Symlinks are unlinked, never followed.
 */
function connectLiveCleanup(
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
            connectLiveCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * The exception that publishing or subscribing throws, or null when it throws nothing.
 */
function connectLiveFailure(
    Application $app,
    string $operation,
): ?Throwable {
    try {
        if ($operation === 'publish') {
            $app->container->get(PublisherInterface::class)->publish('orders', new Message('orders', 'shipped'));
        } else {
            $app->container->get(SubscriberInterface::class)->subscribe('orders');
        }
    } catch (Throwable $exception) {
        return $exception;
    }

    return null;
}

/**
 * The messages of an exception and of every previous one.
 */
function connectLiveChainMessages(
    Throwable $exception,
): string {
    $messages = '';

    for ($link = $exception; $link !== null; $link = $link->getPrevious()) {
        $messages .= $link->getMessage() . "\n";
    }

    return $messages;
}

describe('Live PostgreSQL connect', function (): void {
    beforeEach(function (): void {
        $this->app = null;

        $reason = connectLiveSkipReason();

        if ($reason !== null) {
            $this->markTestSkipped($reason);
        }

        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->prefix = 'cl_' . bin2hex(random_bytes(4)) . '_';
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if (isset($this->base)) {
            connectLiveCleanup($this->base);
        }

        foreach ($this->savedEnv ?? [] as $key => [$env, $process]) {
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
        'throws a PubSubException when the server rejects the password',
        function (string $operation, string $where): void {
            $password = 'wrong-' . bin2hex(random_bytes(8));
            $this->base = connectLiveProject($password, $this->prefix);
            $this->app = Application::boot($this->base);
            $app = $this->app;

            $failure = $where === 'fiber'
                ? async(static fn (): ?Throwable => connectLiveFailure($app, $operation))
                    ->await(new TimeoutCancellation(15.0))
                : connectLiveFailure($app, $operation);

            $host = getenv('MARKO_TEST_PGSQL_HOST');
            $port = getenv('MARKO_TEST_PGSQL_PORT') ?: 5432;
            $expectedContext = "failed: $host:$port: ";

            expect($failure)->toBeInstanceOf(PubSubException::class)
                ->and($failure->getContext())->toContain($expectedContext)
                ->and($failure->getContext() . connectLiveChainMessages($failure))
                ->toContain('password authentication failed')
                ->not->toContain($password)
                ->and($failure->getMessage() . $failure->getSuggestion())->not->toContain($password);
        },
    )->with(['publish', 'subscribe'])->with(['main', 'fiber']);

    it('checks the server once for each connection', function (): void {
        $this->base = connectLiveProject((string) getenv('MARKO_TEST_PGSQL_PASSWORD'), $this->prefix);
        $this->app = Application::boot($this->base);
        $connection = new ConnectLiveCountingConnection(
            host: (string) getenv('MARKO_TEST_PGSQL_HOST'),
            port: (int) (getenv('MARKO_TEST_PGSQL_PORT') ?: 5432),
            user: getenv('MARKO_TEST_PGSQL_USERNAME') ?: 'postgres',
            password: (string) getenv('MARKO_TEST_PGSQL_PASSWORD'),
            database: getenv('MARKO_TEST_PGSQL_DATABASE') ?: 'marko_test',
        );
        $config = $this->app->container->get(PubSubConfig::class);
        $publisher = new PgSqlPublisher($connection, $config);
        $subscriber = new PgSqlSubscriber($connection, $config);

        $publisher->publish('orders', new Message('orders', 'first'));
        $publisher->publish('orders', new Message('orders', 'second'));
        $subscriber->subscribe('orders')->cancel();
        $subscriber->subscribe('orders')->cancel();

        expect($connection->checks)->toBe(1);
    });

    it('delivers a message over a working connection', function (): void {
        $this->base = connectLiveProject((string) getenv('MARKO_TEST_PGSQL_PASSWORD'), $this->prefix);
        $this->app = Application::boot($this->base);
        $subscription = $this->app->container->get(SubscriberInterface::class)->subscribe('orders');
        $publisher = $this->app->container->get(PublisherInterface::class);

        try {
            $received = async(static function () use ($subscription): Message {
                foreach ($subscription->getIterator(Duration::fromMilliseconds(250)) as $message) {
                    if ($message !== null) {
                        return $message;
                    }
                }

                throw new RuntimeException('The subscription ended without a message.');
            });

            $publisher->publish('orders', new Message('orders', 'shipped'));
            $message = $received->await(new TimeoutCancellation(15.0, 'Timed out waiting for the message'));

            expect($message->channel)->toBe('orders')
                ->and($message->payload)->toBe('shipped');
        } finally {
            $subscription->cancel();
        }
    });
});
