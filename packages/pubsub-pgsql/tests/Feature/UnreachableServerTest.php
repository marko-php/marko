<?php

declare(strict_types=1);

namespace Marko\PubSub\PgSql\Tests\Feature;

use function Amp\async;
use function Amp\delay;

use Amp\Sql\SqlConnectionException;
use Amp\TimeoutCancellation;
use Marko\Core\Application;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;
use RuntimeException;
use Throwable;

/**
 * Build a project whose vendor/marko/* link to this monorepo, so the real module.php files run,
 * with a pubsub-pgsql config that points at a port nothing listens on.
 */
function unreachablePgSqlProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-pubsub-pgsql-unreachable-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['core', 'config', 'pubsub', 'pubsub-pgsql'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/pubsub-pgsql.php",
        <<<'PHP'
            <?php

            return [
                'host' => '127.0.0.1',
                'port' => 1,
                'user' => 'app',
                'password' => 'pgsql-secret-0a1b2c3d',
                'database' => 'shop',
                'sslmode' => null,
            ];
            PHP,
    );

    return $base;
}

/**
 * Delete a project built by unreachablePgSqlProject(). Symlinks are unlinked, never followed.
 */
function unreachablePgSqlCleanup(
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
            unreachablePgSqlCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Publish or subscribe through the booted app, the way an application does.
 */
function unreachablePgSqlAttempt(
    Application $app,
    string $operation,
): void {
    if ($operation === 'publish') {
        $app->container->get(PublisherInterface::class)->publish('orders', new Message('orders', 'shipped'));

        return;
    }

    $app->container->get(SubscriberInterface::class)->subscribe('orders');
}

/**
 * The exception the attempt throws, or null when it throws nothing.
 */
function unreachablePgSqlFailure(
    Application $app,
    string $operation,
): ?Throwable {
    try {
        unreachablePgSqlAttempt($app, $operation);
    } catch (Throwable $exception) {
        return $exception;
    }

    return null;
}

/**
 * Every message in a chain of previous exceptions.
 */
function unreachablePgSqlChainMessages(
    Throwable $exception,
): string {
    $messages = '';

    for ($link = $exception; $link !== null; $link = $link->getPrevious()) {
        $messages .= $link->getMessage() . "\n";
    }

    return $messages;
}

describe('Unreachable PostgreSQL server', function (): void {
    beforeEach(function (): void {
        $this->app = null;

        if (!extension_loaded('pgsql')) {
            if (getenv('CI') !== false) {
                throw new RuntimeException('ext-pgsql is not loaded, and the unreachable server tests need it in CI.');
            }

            $this->markTestSkipped('ext-pgsql is not loaded.');
        }

        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = unreachablePgSqlProject();
        $this->app = Application::boot($this->base);
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if (isset($this->base)) {
            unreachablePgSqlCleanup($this->base);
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
        'throws a PubSubException that names the host and port when the server cannot be reached',
        function (string $operation): void {
            $failure = unreachablePgSqlFailure($this->app, $operation);

            expect($failure)->toBeInstanceOf(PubSubException::class)
                ->and($failure->getMessage())->toBe("Failed to connect to pub/sub driver 'pgsql'.")
                ->and($failure->getContext())->toContain('failed: 127.0.0.1:1: ');
        },
    )->with(['publish', 'subscribe']);

    it(
        'keeps the original error as the previous exception',
        function (string $operation): void {
            $failure = unreachablePgSqlFailure($this->app, $operation);

            expect($failure)->toBeInstanceOf(PubSubException::class)
                ->and($failure->getPrevious())->toBeInstanceOf(SqlConnectionException::class)
                ->and(unreachablePgSqlChainMessages($failure->getPrevious()))->toContain('Connection refused');
        },
    )->with(['publish', 'subscribe']);

    it(
        'fails in the fiber that connects and leaves the event loop running',
        function (string $operation): void {
            $app = $this->app;
            $failure = async(static fn (): ?Throwable => unreachablePgSqlFailure($app, $operation))
                ->await(new TimeoutCancellation(10.0));

            delay(0.01);

            expect($failure)->toBeInstanceOf(PubSubException::class);
        },
    )->with(['publish', 'subscribe']);

    it(
        'keeps the password out of the exception',
        function (string $operation): void {
            $failure = unreachablePgSqlFailure($this->app, $operation);

            expect($failure)->toBeInstanceOf(PubSubException::class)
                ->and($failure->getMessage() . $failure->getContext() . $failure->getSuggestion())
                ->not->toContain('pgsql-secret-0a1b2c3d')
                ->and(unreachablePgSqlChainMessages($failure))->not->toContain('pgsql-secret-0a1b2c3d');
        },
    )->with(['publish', 'subscribe']);
});
