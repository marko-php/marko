<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Jobs;

use Closure;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Http\Contracts\HttpClientInterface;
use Marko\Http\HttpResponse;
use Marko\Queue\QueueInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeQueue;
use Marko\Webhook\Config\WebhookConfig;
use Marko\Webhook\Contracts\WebhookAttemptRepositoryInterface;
use Marko\Webhook\Contracts\WebhookDispatcherInterface;
use Marko\Webhook\Entity\WebhookAttempt;
use Marko\Webhook\Jobs\DispatchWebhookJob;
use Marko\Webhook\Sending\WebhookDeliveryService;
use Marko\Webhook\Sending\WebhookDispatcher;
use Marko\Webhook\Tests\Fixtures\FakeEncryptor;
use Marko\Webhook\Tests\Fixtures\FakeHostResolver;
use Marko\Webhook\Value\SealedWebhookPayload;
use Marko\Webhook\Value\WebhookPayload;
use Marko\Webhook\Value\WebhookResponse;
use RuntimeException;
use Time\Duration;

describe('DispatchWebhookJob retry', function (): void {
    it('retries failed deliveries with exponential backoff', function (): void {
        $payload = new WebhookPayload(
            url: 'https://example.com/webhook',
            event: 'order.created',
            data: ['order_id' => 123],
            secret: 'my-signing-secret',
        );

        $httpClient = new class () implements HttpClientInterface
        {
            public function request(
                string $method,
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function get(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function post(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function put(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function patch(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function delete(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }
        };

        $savedAttempts = [];
        $attemptRepository = new class ($savedAttempts) implements WebhookAttemptRepositoryInterface
        {
            public function __construct(
                private array &$savedAttempts,
            ) {}

            public function save(
                WebhookAttempt $attempt,
            ): WebhookAttempt {
                $this->savedAttempts[] = $attempt;

                return $attempt;
            }
        };

        $config = new FakeConfigRepository([
            'webhook.max_retries' => 3,
            'webhook.retry_delay' => 60,
        ]);

        $dispatcher = new WebhookDispatcher(
            $httpClient,
            new FakeClock(),
            new WebhookConfig(new FakeConfigRepository([
                'webhook.timeout' => 30,
                'webhook.max_retries' => 3,
                'webhook.retry_delay' => 60,
                'webhook.timestamp_tolerance' => 300,
                'webhook.max_body_bytes' => 1048576,
                'webhook.max_response_bytes' => 65536,
                'webhook.replay_protection' => false,
            ])),
            FakeHostResolver::policy(),
        );
        $deliveryService = new WebhookDeliveryService(
            $attemptRepository,
            new FakeClock(),
            DatabaseTimezoneConfig::fromName('UTC'),
        );
        $fakeQueue = new FakeQueue();

        $container = new readonly class ($dispatcher, $deliveryService, $config, $fakeQueue) implements ContainerInterface
        {
            public function __construct(
                private WebhookDispatcher $dispatcher,
                private WebhookDeliveryService $deliveryService,
                private ConfigRepositoryInterface $config,
                private QueueInterface $queue,
            ) {}

            public function get(
                string $id,
            ): object {
                return match ($id) {
                    EncryptorInterface::class => new FakeEncryptor(),
                    WebhookDispatcherInterface::class => $this->dispatcher,
                    WebhookDeliveryService::class => $this->deliveryService,
                    ConfigRepositoryInterface::class => $this->config,
                    QueueInterface::class => $this->queue,
                    default => throw new RuntimeException("No binding for: $id"),
                };
            }

            public function has(
                string $id,
            ): bool {
                return true;
            }

            public function bind(
                string $interface,
                string|Closure $implementation,
            ): void {}

            public function singleton(string $id): void {}

            public function instance(
                string $id,
                object $instance,
            ): void {}

            public function call(
                Closure $callable,
            ): mixed {
                return null;
            }

            public function resolvedInstances(
                ?string $interface = null,
            ): array {
                return [];
            }
        };

        // Attempt 1: first failure should re-queue with delay = 60 * 2^1 = 120
        $job = new DispatchWebhookJob(SealedWebhookPayload::seal($payload, new FakeEncryptor()), attemptNumber: 1);
        $job->setContainer($container);
        $job->handle();

        // Should have re-queued with delay
        expect($fakeQueue->pushed)->toHaveCount(1)
            ->and($fakeQueue->pushed[0]['delay'])->toEqual(Duration::fromSeconds(120))
            ->and($fakeQueue->pushed[0]['job'])->toBeInstanceOf(DispatchWebhookJob::class);

        // Failure should have been recorded
        expect($savedAttempts)->toHaveCount(1)
            ->and($savedAttempts[0]->errorMessage)->toBe('Connection timed out')
            ->and($savedAttempts[0]->attemptNumber)->toBe(1);
    });

    it('stops retrying after reaching maximum retry limit from config', function (): void {
        $payload = new WebhookPayload(
            url: 'https://example.com/webhook',
            event: 'order.created',
            data: ['order_id' => 123],
            secret: 'my-signing-secret',
        );

        $httpClient = new class () implements HttpClientInterface
        {
            public function request(
                string $method,
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function get(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function post(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function put(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function patch(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }

            public function delete(
                string $url,
                array $options = [],
            ): HttpResponse {
                throw new RuntimeException('Connection timed out');
            }
        };

        $savedAttempts = [];
        $attemptRepository = new class ($savedAttempts) implements WebhookAttemptRepositoryInterface
        {
            public function __construct(
                private array &$savedAttempts,
            ) {}

            public function save(
                WebhookAttempt $attempt,
            ): WebhookAttempt {
                $this->savedAttempts[] = $attempt;

                return $attempt;
            }
        };

        $config = new FakeConfigRepository([
            'webhook.max_retries' => 3,
            'webhook.retry_delay' => 60,
        ]);

        $dispatcher = new WebhookDispatcher(
            $httpClient,
            new FakeClock(),
            new WebhookConfig(new FakeConfigRepository([
                'webhook.timeout' => 30,
                'webhook.max_retries' => 3,
                'webhook.retry_delay' => 60,
                'webhook.timestamp_tolerance' => 300,
                'webhook.max_body_bytes' => 1048576,
                'webhook.max_response_bytes' => 65536,
                'webhook.replay_protection' => false,
            ])),
            FakeHostResolver::policy(),
        );
        $deliveryService = new WebhookDeliveryService(
            $attemptRepository,
            new FakeClock(),
            DatabaseTimezoneConfig::fromName('UTC'),
        );
        $fakeQueue = new FakeQueue();

        $container = new readonly class ($dispatcher, $deliveryService, $config, $fakeQueue) implements ContainerInterface
        {
            public function __construct(
                private WebhookDispatcher $dispatcher,
                private WebhookDeliveryService $deliveryService,
                private ConfigRepositoryInterface $config,
                private QueueInterface $queue,
            ) {}

            public function get(
                string $id,
            ): object {
                return match ($id) {
                    EncryptorInterface::class => new FakeEncryptor(),
                    WebhookDispatcherInterface::class => $this->dispatcher,
                    WebhookDeliveryService::class => $this->deliveryService,
                    ConfigRepositoryInterface::class => $this->config,
                    QueueInterface::class => $this->queue,
                    default => throw new RuntimeException("No binding for: $id"),
                };
            }

            public function has(
                string $id,
            ): bool {
                return true;
            }

            public function bind(
                string $interface,
                string|Closure $implementation,
            ): void {}

            public function singleton(string $id): void {}

            public function instance(
                string $id,
                object $instance,
            ): void {}

            public function call(
                Closure $callable,
            ): mixed {
                return null;
            }

            public function resolvedInstances(
                ?string $interface = null,
            ): array {
                return [];
            }
        };

        // Attempt 3 = max_retries, should NOT re-queue
        $job = new DispatchWebhookJob(SealedWebhookPayload::seal($payload, new FakeEncryptor()), attemptNumber: 3);
        $job->setContainer($container);
        $job->handle();

        // Should NOT have re-queued
        expect($fakeQueue->pushed)->toBeEmpty();

        // Should have recorded the final failure
        expect($savedAttempts)->toHaveCount(1)
            ->and($savedAttempts[0]->errorMessage)->toBe('Connection timed out')
            ->and($savedAttempts[0]->attemptNumber)->toBe(3);
    });
});

/**
 * Runs one failed delivery of a job at the given attempt and returns the queue that recorded the retry.
 */
function failedWebhookDeliveryQueue(
    int $retryDelay,
    int $attemptNumber,
    int $maxRetries = PHP_INT_MAX,
): FakeQueue {
    $queue = new FakeQueue();
    $config = new FakeConfigRepository([
        'webhook.max_retries' => $maxRetries,
        'webhook.retry_delay' => $retryDelay,
    ]);
    $dispatcher = new class () implements WebhookDispatcherInterface
    {
        public function dispatch(
            WebhookPayload $payload,
        ): WebhookResponse {
            throw new RuntimeException('Connection timed out');
        }
    };
    $deliveryService = new WebhookDeliveryService(
        new class () implements WebhookAttemptRepositoryInterface
        {
            public function save(
                WebhookAttempt $attempt,
            ): WebhookAttempt {
                return $attempt;
            }
        },
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
    );
    $container = new readonly class ($dispatcher, $deliveryService, $config, $queue) implements ContainerInterface
    {
        public function __construct(
            private WebhookDispatcherInterface $dispatcher,
            private WebhookDeliveryService $deliveryService,
            private ConfigRepositoryInterface $config,
            private QueueInterface $queue,
        ) {}

        public function get(
            string $id,
        ): object {
            return match ($id) {
                EncryptorInterface::class => new FakeEncryptor(),
                WebhookDispatcherInterface::class => $this->dispatcher,
                WebhookDeliveryService::class => $this->deliveryService,
                ConfigRepositoryInterface::class => $this->config,
                QueueInterface::class => $this->queue,
                default => throw new RuntimeException("No binding for: $id"),
            };
        }

        public function has(
            string $id,
        ): bool {
            return true;
        }

        public function bind(
            string $interface,
            string|Closure $implementation,
        ): void {}

        public function singleton(string $id): void {}

        public function instance(
            string $id,
            object $instance,
        ): void {}

        public function call(
            Closure $callable,
        ): mixed {
            return null;
        }

        public function resolvedInstances(
            ?string $interface = null,
        ): array {
            return [];
        }
    };

    $payload = new WebhookPayload(
        url: 'https://example.com/webhook',
        event: 'order.created',
        data: ['order_id' => 123],
        secret: 'my-signing-secret',
    );
    $job = new DispatchWebhookJob(SealedWebhookPayload::seal($payload, new FakeEncryptor()), $attemptNumber);
    $job->setContainer($container);
    $job->handle();

    return $queue;
}

describe('DispatchWebhookJob retry delay', function (): void {
    it('queues a retry after the retry delay times two to the power of the attempt number, as a Duration', function (
        int $attemptNumber,
        int $expectedSeconds,
    ): void {
        $queue = failedWebhookDeliveryQueue(retryDelay: 60, attemptNumber: $attemptNumber);

        expect($queue->pushed)->toHaveCount(1)
            ->and($queue->pushed[0]['delay'])->toEqual(Duration::fromSeconds($expectedSeconds));
    })->with([
        'attempt 1' => [1, 120],
        'attempt 2' => [2, 240],
        'attempt 3' => [3, 480],
    ]);

    it('queues a retry with a zero Duration when webhook.retry_delay is 0', function (): void {
        $queue = failedWebhookDeliveryQueue(retryDelay: 0, attemptNumber: 5);

        expect($queue->pushed[0]['delay'])->toEqual(Duration::fromSeconds(0));
    });

    it('does not fail with a time overflow when the doubled delay passes the representable range', function (): void {
        $queue = failedWebhookDeliveryQueue(retryDelay: 9_000_000_000, attemptNumber: 1);

        expect($queue->pushed)->toHaveCount(1)
            ->and($queue->pushed[0]['delay'])->toEqual(Duration::fromSeconds(167_772_160));
    });

    it('uses a base retry delay above 24 hours unchanged at any attempt', function (
        int $retryDelay,
        int $attemptNumber,
    ): void {
        $queue = failedWebhookDeliveryQueue(retryDelay: $retryDelay, attemptNumber: $attemptNumber);

        expect($queue->pushed[0]['delay'])->toEqual(Duration::fromSeconds($retryDelay));
    })->with([
        'base 172800 attempt 1' => [172_800, 1],
        'base 172800 attempt 2' => [172_800, 2],
        'base 172800 attempt 24' => [172_800, 24],
        'base 172800 attempt 1000' => [172_800, 1000],
        'base 86400 attempt 1' => [86_400, 1],
        'base 86400 attempt 1000' => [86_400, 1000],
    ]);

    it('queues no retry at the highest attempt number', function (): void {
        $queue = failedWebhookDeliveryQueue(retryDelay: 60, attemptNumber: PHP_INT_MAX);

        expect($queue->pushed)->toBeEmpty();
    });

    it('names webhook.retry_delay when the configured delay is negative', function (): void {
        expect(fn () => failedWebhookDeliveryQueue(retryDelay: -5, attemptNumber: 1))
            ->toThrow(InvalidDurationException::class, "webhook.retry_delay': -5 seconds is negative");
    });

    it('caps the doubled retry delay at 24 hours', function (
        int $attemptNumber,
        int $expectedSeconds,
    ): void {
        $queue = failedWebhookDeliveryQueue(retryDelay: 60, attemptNumber: $attemptNumber);

        expect($queue->pushed[0]['delay'])->toEqual(Duration::fromSeconds($expectedSeconds));
    })->with([
        'attempt 1' => [1, 120],
        'attempt 10' => [10, 61_440],
        'attempt 11' => [11, 86_400],
        'attempt 24' => [24, 86_400],
        'attempt 62' => [62, 86_400],
        'attempt 63' => [63, 86_400],
        'attempt 64' => [64, 86_400],
        'attempt 1000' => [1000, 86_400],
        'attempt PHP_INT_MAX - 1' => [PHP_INT_MAX - 1, 86_400],
    ]);
});
