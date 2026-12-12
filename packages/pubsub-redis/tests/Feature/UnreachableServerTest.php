<?php

declare(strict_types=1);

namespace Marko\PubSub\Redis\Tests\Feature;

use function Amp\async;

use Amp\Redis\Connection\RedisConnectionException;
use Amp\Socket\DnsSocketConnector;

use function Amp\Socket\socketConnector;

use Amp\TimeoutCancellation;
use Marko\Core\Application;
use Marko\PubSub\Exceptions\PubSubException;
use Marko\PubSub\Message;
use Marko\PubSub\PublisherInterface;
use Marko\PubSub\SubscriberInterface;
use RuntimeException;
use Throwable;
use Time\Duration;

const UNREACHABLE_REDIS_PASSWORD = 'redis-secret-0a1b2c3d';

/**
 * Build a project whose vendor/marko/* link to this monorepo, so the real module.php files run,
 * with a pubsub-redis config that points at a port nothing listens on.
 */
function unreachableRedisProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-pubsub-redis-unreachable-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['core', 'config', 'pubsub', 'pubsub-redis'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $password = UNREACHABLE_REDIS_PASSWORD;

    file_put_contents(
        "$base/config/pubsub-redis.php",
        <<<PHP
            <?php

            return [
                'host' => '127.0.0.1',
                'port' => 1,
                'password' => '$password',
                'database' => 0,
                'scheme' => 'tcp',
            ];
            PHP,
    );

    return $base;
}

/**
 * Delete a project built by unreachableRedisProject(). Symlinks are unlinked, never followed.
 */
function unreachableRedisCleanup(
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
            unreachableRedisCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Run the operation against the unreachable server and return what it threw, or null when it threw
 * nothing. The loop of a subscription gives up itself after 10 seconds, so that null ticks for ever
 * show up as a failure.
 *
 * @param 'publish'|'subscribe'|'psubscribe' $operation
 */
function unreachableRedisAttempt(
    Application $app,
    string $operation,
    ?Duration $idleAfter = null,
): ?Throwable {
    return async(static function () use ($app, $operation, $idleAfter): ?Throwable {
        try {
            if ($operation === 'publish') {
                $app->container->get(PublisherInterface::class)->publish('orders', new Message('orders', 'payload'));

                return null;
            }

            $subscriber = $app->container->get(SubscriberInterface::class);
            $subscription = $operation === 'psubscribe'
                ? $subscriber->psubscribe('orders.*')
                : $subscriber->subscribe('orders');
            $deadline = hrtime(true) + 10_000_000_000;

            foreach ($subscription->getIterator($idleAfter) as $unused) {
                if (hrtime(true) > $deadline) {
                    return new RuntimeException('The loop kept running and never reported the error');
                }
            }

            return null;
        } catch (Throwable $throwable) {
            return $throwable;
        }
    })->await(new TimeoutCancellation(10.0, 'The attempt did not finish'));
}

describe('An unreachable Redis server', function (): void {
    beforeEach(function (): void {
        $this->socketConnector = socketConnector();
        // One attempt instead of amphp's three, so a refused connect fails in milliseconds
        socketConnector(new DnsSocketConnector());

        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = unreachableRedisProject();
        $this->app = Application::boot($this->base);
    });

    afterEach(function (): void {
        socketConnector($this->socketConnector);

        $this->app?->shutdown();
        unreachableRedisCleanup($this->base);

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
        'throws a PubSubException that names the host and port when the server cannot be reached',
        function (string $operation): void {
            $thrown = unreachableRedisAttempt($this->app, $operation);

            expect($thrown)->toBeInstanceOf(PubSubException::class)
                ->and($thrown->getMessage())->toBe("Failed to connect to pub/sub driver 'redis'.")
                ->and($thrown->getContext())->toContain('failed: 127.0.0.1:1: ');
        },
    )->with(['publish', 'subscribe']);

    it('keeps the original error as the previous exception', function (string $operation): void {
        $thrown = unreachableRedisAttempt($this->app, $operation);

        expect($thrown)->toBeInstanceOf(PubSubException::class)
            ->and($thrown->getPrevious())->toBeInstanceOf(RedisConnectionException::class);
    })->with(['publish', 'subscribe']);

    it('throws a PubSubException from a pattern subscription when the server cannot be reached', function (): void {
        $thrown = unreachableRedisAttempt($this->app, 'psubscribe');

        expect($thrown)->toBeInstanceOf(PubSubException::class)
            ->and($thrown->getContext())->toContain('failed: 127.0.0.1:1: ');
    });

    it('throws a PubSubException while reading with an idle interval', function (): void {
        $thrown = unreachableRedisAttempt($this->app, 'subscribe', Duration::fromMilliseconds(5));

        expect($thrown)->toBeInstanceOf(PubSubException::class)
            ->and($thrown->getContext())->toContain('failed: 127.0.0.1:1: ');
    });

    it('keeps the password out of the exception', function (string $operation): void {
        $thrown = unreachableRedisAttempt($this->app, $operation);
        $reported = '';

        for ($exception = $thrown; $exception !== null; $exception = $exception->getPrevious()) {
            $reported .= $exception->getMessage();
        }

        expect($thrown)->toBeInstanceOf(PubSubException::class)
            ->and($reported . $thrown->getContext() . $thrown->getSuggestion())
            ->not->toContain(UNREACHABLE_REDIS_PASSWORD);
    })->with(['publish', 'subscribe']);
});
