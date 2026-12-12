<?php

declare(strict_types=1);

namespace Marko\Webhook\Jobs;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Encryption\Exceptions\DecryptionException;
use Marko\Http\Exceptions\ResponseTooLargeException;
use Marko\Queue\ContainerAwareJobInterface;
use Marko\Queue\Job;
use Marko\Queue\JobEnvelope;
use Marko\Queue\QueueInterface;
use Marko\Webhook\Contracts\WebhookDispatcherInterface;
use Marko\Webhook\Exceptions\InvalidWebhookPayloadException;
use Marko\Webhook\Exceptions\UnsafeWebhookUrlException;
use Marko\Webhook\Sending\WebhookDeliveryService;
use Marko\Webhook\Value\SealedWebhookPayload;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Random\RandomException;
use RuntimeException;
use Throwable;
use Time\Duration;

/**
 * Sends one webhook delivery from the queue. The job carries a SealedWebhookPayload, so the signing
 * secret is stored encrypted in the queue backend and only decrypted (with the bound EncryptorInterface)
 * at send time. Queue deliveries with WebhookQueue::push(), which seals the payload for you.
 */
class DispatchWebhookJob extends Job implements ContainerAwareJobInterface
{
    /**
     * The longest the doubling may reach, 24 hours: an endpoint that stays down is retried about once a day
     * instead of waiting months or years. It applies to the doubling, not to a longer base the app chose.
     */
    private const int MAX_DOUBLED_DELAY_SECONDS = 86_400;

    /**
     * The longest delay of any kind, 2^24 * 10 seconds. It only guards a base above 24 hours, because RabbitMQ
     * refuses a message expiration above 10 years.
     */
    private const int MAX_RETRY_DELAY_SECONDS = 167_772_160;

    /**
     * 2^17 is the first power of two above 24 hours, so a larger shift changes nothing and could overflow.
     */
    private const int MAX_BACKOFF_EXPONENT = 17;

    private ?ContainerInterface $container = null;

    public function __construct(
        public readonly SealedWebhookPayload $payload,
        public readonly int $attemptNumber = 1,
    ) {}

    public function setContainer(
        ContainerInterface $container,
    ): void {
        $this->container = $container;
    }

    public function setJobEnvelope(
        JobEnvelope $jobEnvelope,
    ): void {
        // Not needed for this job — HMAC envelope is only for AsyncObserverJob event data
    }

    public function releaseContainer(): void
    {
        $this->container = null;
    }

    /**
     * @throws RuntimeException|ContainerExceptionInterface|NotFoundExceptionInterface|DecryptionException|InvalidWebhookPayloadException|RandomException|InvalidDurationException
     */
    public function handle(): void
    {
        if ($this->container === null) {
            throw new RuntimeException(
                'DispatchWebhookJob::handle() was called without a container. '
                . 'Call setContainer() before handle() to provide the DI container for service resolution.',
            );
        }

        /** @var EncryptorInterface $encryptor */
        $encryptor = $this->container->get(EncryptorInterface::class);
        $payload = $this->payload->unseal($encryptor);

        $dispatcher = $this->container->get(WebhookDispatcherInterface::class);
        $deliveryService = $this->container->get(WebhookDeliveryService::class);

        // Only the send sits in the try: a failure while recording a delivered webhook must surface,
        // not be mistaken for a failed delivery and re-sent.
        try {
            $response = $dispatcher->dispatch($payload);
        } catch (UnsafeWebhookUrlException|InvalidWebhookPayloadException|ResponseTooLargeException $e) {
            // The URL policy rejected the destination, or the data cannot be encoded: nothing was sent,
            // and a retry would fail the same way. An oversize response fails the same way every time,
            // and the receiver may already have accepted the delivery, so a retry would only re-send it.
            $deliveryService->recordFailure($payload, $e->getMessage(), $this->attemptNumber);

            return;
        } catch (Throwable $e) {
            // Transport failure: the receiver never answered.
            $deliveryService->recordFailure($payload, $e->getMessage(), $this->attemptNumber);
            $this->scheduleRetry($this->container);

            return;
        }

        if ($response->successful) {
            $deliveryService->recordSuccess($payload, $response, $this->attemptNumber);

            return;
        }

        $deliveryService->recordRejection($payload, $response, $this->attemptNumber);

        // 408, 429 and 5xx may succeed later; other non-2xx statuses are final.
        if ($response->isRetryable()) {
            $this->scheduleRetry($this->container);
        }
    }

    /**
     * Re-queue the next attempt with exponential backoff, unless retries are exhausted or not configured.
     * The retry carries the same sealed payload, so it keeps the delivery ID (X-Webhook-Id).
     *
     * @throws ContainerExceptionInterface|NotFoundExceptionInterface|InvalidDurationException
     */
    private function scheduleRetry(
        ContainerInterface $container,
    ): void {
        try {
            /** @var ConfigRepositoryInterface $config */
            $config = $container->get(ConfigRepositoryInterface::class);
            $maxRetries = $config->getInt('webhook.max_retries');
            $retryDelay = $config->getInt('webhook.retry_delay');
        } catch (ConfigNotFoundException) {
            // Without retry config the attempt is recorded but never retried.
            return;
        }

        if ($this->attemptNumber >= $maxRetries) {
            return;
        }

        /** @var QueueInterface $queue */
        $queue = $container->get(QueueInterface::class);
        $queue->later(
            $this->retryDelayFor($retryDelay),
            new self($this->payload, $this->attemptNumber + 1),
        );
    }

    /**
     * The base delay doubled once per attempt, never above 24 hours. A base above 24 hours is used unchanged.
     *
     * @throws InvalidDurationException
     */
    private function retryDelayFor(
        int $retryDelay,
    ): Duration {
        $baseSeconds = Durations::ofSeconds($retryDelay, 'webhook.retry_delay')->seconds;

        if ($baseSeconds > self::MAX_DOUBLED_DELAY_SECONDS) {
            return Duration::fromSeconds(min($baseSeconds, self::MAX_RETRY_DELAY_SECONDS));
        }

        $growth = 1 << min($this->attemptNumber, self::MAX_BACKOFF_EXPONENT);

        return Duration::fromSeconds(min($baseSeconds * $growth, self::MAX_DOUBLED_DELAY_SECONDS));
    }
}
