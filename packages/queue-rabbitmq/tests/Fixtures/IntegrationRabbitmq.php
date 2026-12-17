<?php

declare(strict_types=1);

namespace Marko\Queue\Rabbitmq\Tests\Fixtures;

use Exception;
use Marko\Core\Support\ErrorCapture;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobInterface;
use Marko\Queue\Rabbitmq\Exceptions\RabbitmqException;
use Marko\Queue\Rabbitmq\Exchange\ExchangeConfig;
use Marko\Queue\Rabbitmq\Exchange\ExchangeType;
use Marko\Queue\Rabbitmq\RabbitmqConnection;
use Marko\Queue\Rabbitmq\RabbitmqQueue;
use Marko\Testing\Fake\FakeConfigRepository;
use RuntimeException;
use Throwable;

/**
 * The live RabbitMQ broker for queue-rabbitmq integration tests: MARKO_TEST_RABBITMQ_HOST and
 * MARKO_TEST_RABBITMQ_PORT (default 5672), user and password guest, vhost /.
 *
 * Unlike the Redis fixture there is no default host: the live tests delete queues, among them
 * failed_jobs, so they run only on a broker that was named for tests. Tests skip with the reason when
 * the host is unset or unreachable; with MARKO_INTEGRATION_REQUIRED set (CI) either is a failure instead.
 */
class IntegrationRabbitmq
{
    private static bool $probed = false;

    private static ?string $unreachableReason = null;

    public static function host(): ?string
    {
        return getenv('MARKO_TEST_RABBITMQ_HOST') ?: null;
    }

    public static function port(): int
    {
        return (int) (getenv('MARKO_TEST_RABBITMQ_PORT') ?: 5672);
    }

    /**
     * @throws RuntimeException when MARKO_INTEGRATION_REQUIRED is set and the broker is not available
     */
    public static function unavailable(): bool
    {
        if (!self::$probed) {
            self::$probed = true;

            self::$unreachableReason = self::probe();
        }

        $required = in_array(strtolower((string) getenv('MARKO_INTEGRATION_REQUIRED')), ['1', 'true', 'yes'], true);

        if (
            self::$unreachableReason !== null
            && $required
        ) {
            throw new RuntimeException(
                'MARKO_INTEGRATION_REQUIRED is set but RabbitMQ is not available: ' . self::skipReason(),
            );
        }

        return self::$unreachableReason !== null;
    }

    public static function skipReason(): string
    {
        $hint = 'Start one (e.g. `docker run -p 5672:5672 rabbitmq:4`) and set MARKO_TEST_RABBITMQ_HOST=127.0.0.1'
            . ' and, when the port differs, MARKO_TEST_RABBITMQ_PORT.';

        return self::host() === null
            ? 'MARKO_TEST_RABBITMQ_HOST is not set, so no broker is used: the tests delete queues and run only'
                . ' on a broker meant for tests. ' . $hint
            : sprintf(
                'RabbitMQ is not reachable at %s:%d: %s. %s',
                self::host(),
                self::port(),
                self::$unreachableReason,
                $hint,
            );
    }

    /**
     * A new connection to the test broker. The host must be 127.0.0.1: RabbitmqConnection refuses guest/guest
     * on a host that is not loopback.
     *
     * @throws RabbitmqException
     */
    public static function connection(): RabbitmqConnection
    {
        return new RabbitmqConnection(
            host: (string) self::host(),
            port: self::port(),
        );
    }

    /**
     * A name no other test or run uses, for a queue or an exchange.
     *
     * @throws Exception
     */
    public static function uniqueName(
        string $prefix,
    ): string {
        return $prefix . '-' . bin2hex(random_bytes(6));
    }

    public static function envelope(): JobEnvelope
    {
        return new JobEnvelope(new EncryptionConfig(new FakeConfigRepository([
            'encryption.key' => 'test-hmac-key-for-queue-rabbitmq',
            'encryption.previous_keys' => [],
        ])));
    }

    public static function queue(
        RabbitmqConnection $connection,
        string $exchange,
    ): RabbitmqQueue {
        return new RabbitmqQueue(
            $connection,
            new ExchangeConfig(name: $exchange, type: ExchangeType::Direct),
            self::envelope(),
        );
    }

    /**
     * Pop jobs from a queue until one arrives or the deadline passes.
     *
     * @throws Exception
     */
    public static function awaitJob(
        RabbitmqQueue $queue,
        string $queueName,
        float $deadlineSeconds,
    ): ?JobInterface {
        $deadline = microtime(true) + $deadlineSeconds;

        do {
            $job = $queue->pop($queueName);

            if ($job !== null) {
                return $job;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        return null;
    }

    /**
     * Delete queues and an exchange on a connection of its own, ignoring what is already gone.
     *
     * @param list<string> $queues
     * @param list<string> $exchanges
     * @throws RabbitmqException
     */
    public static function cleanUp(
        array $queues,
        array $exchanges,
    ): void {
        if (
            $queues === []
            && $exchanges === []
        ) {
            return;
        }

        $connection = self::connection();

        foreach ($queues as $name) {
            $connection->channel()->queue_delete($name);
        }

        foreach ($exchanges as $name) {
            $connection->channel()->exchange_delete($name);
        }

        $connection->disconnect();
    }

    private static function probe(): ?string
    {
        if (self::host() === null) {
            return 'no host';
        }

        try {
            // php-amqplib raises warnings while it connects, which PHPUnit would record
            ErrorCapture::run($warning, function (): void {
                $connection = self::connection();
                $connection->channel();
                $connection->disconnect();
            });
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }
}
