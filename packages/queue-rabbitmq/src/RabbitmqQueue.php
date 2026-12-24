<?php

declare(strict_types=1);

namespace Marko\Queue\Rabbitmq;

use Exception;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobIdGenerator;
use Marko\Queue\JobInterface;
use Marko\Queue\PushResult;
use Marko\Queue\QueueInterface;
use Marko\Queue\Rabbitmq\Exceptions\RabbitmqException;
use Marko\Queue\Rabbitmq\Exchange\ExchangeConfig;
use Marko\Queue\Rabbitmq\Exchange\ExchangeType;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Random\RandomException;
use Time\Duration;

class RabbitmqQueue implements QueueInterface
{
    /**
     * Seconds release() waits for the broker to confirm a republished job before giving up.
     */
    private const int CONFIRM_TIMEOUT_SECONDS = 10;

    /**
     * Milliseconds a delay queue lives after its last declare, on top of its delay.
     */
    private const int DELAY_QUEUE_GRACE_MILLISECONDS = 60_000;

    /** @var array<string, true> */
    private array $declaredQueues = [];

    private bool $exchangeDeclared = false;

    /** @var array<string, int> */
    private array $deliveryTags = [];

    /** @var array<string, string> */
    private array $queueNames = [];

    private bool $confirmsEnabled = false;

    private bool $publishNacked = false;

    public function __construct(
        private readonly RabbitmqConnection $connection,
        private readonly ExchangeConfig $exchangeConfig,
        private readonly JobEnvelope $jobEnvelope,
        private readonly string $defaultQueue = 'default',
        private readonly JobIdGenerator $jobIdGenerator = new JobIdGenerator(),
    ) {}

    /**
     * @throws RandomException|Exception
     */
    public function push(
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        $this->declare($queue);

        $id = $this->jobIdGenerator->generate();
        $job->setId($id);

        $queueName = $queue ?? $this->defaultQueue;

        $message = new AMQPMessage(
            $this->jobEnvelope->wrap($job->serialize()),
            [
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'application_headers' => new AMQPTable(['job_id' => $id]),
            ],
        );

        $this->connection->channel()->basic_publish(
            $message,
            $this->exchangeConfig->name,
            $this->resolveRoutingKey($queueName),
        );

        return PushResult::pushed($id);
    }

    /**
     * @throws RandomException|Exception|InvalidDurationException
     */
    public function later(
        Duration $delay,
        JobInterface $job,
        ?string $queue = null,
    ): PushResult {
        $this->declare($queue);

        $queueName = $queue ?? $this->defaultQueue;

        $id = $this->jobIdGenerator->generate();
        $job->setId($id);

        $this->publishDelayed($queueName, $delay, $this->jobEnvelope->wrap($job->serialize()), $id);

        return PushResult::pushed($id);
    }

    /**
     * Pop the next job, rejecting any message that cannot be turned into one.
     *
     * A message with a bad signature (tampering, or a key that is no longer listed in ENCRYPTION_PREVIOUS_KEYS),
     * a missing job_id header, or a payload that is not a job is rejected without requeue, so the
     * broker drops it or routes it to the queue's dead-letter exchange, and the next message is
     * tried. Requeueing it would hand the same poison message to every worker forever.
     *
     * @throws Exception|SerializationException
     */
    public function pop(
        ?string $queue = null,
        bool $block = false,
    ): ?JobInterface {
        // An empty or malformed key is a configuration error: throw before a message is taken. After this probe,
        // any SerializationException from verifyAndUnwrap() is a problem with the message itself.
        $this->jobEnvelope->wrap('');

        $this->declare($queue);

        $queueName = $queue ?? $this->defaultQueue;
        $channel = $this->connection->channel();

        while (($message = $channel->basic_get($queueName)) !== null) {
            try {
                [$job, $jobId] = $this->decodeMessage($message, $queueName);
            } catch (SerializationException|RabbitmqException $e) {
                $this->rejectUndecodableMessage($channel, $message, $queueName, $e);

                continue;
            }

            $this->deliveryTags[$jobId] = $message->getDeliveryTag();
            $this->queueNames[$jobId] = $queueName;

            return $job;
        }

        return null;
    }

    /**
     * @throws Exception
     */
    public function size(
        ?string $queue = null,
    ): int {
        // A passive declare of a queue that does not exist makes the broker close the channel
        $this->declare($queue);

        $queueName = $queue ?? $this->defaultQueue;
        [, $messageCount] = $this->connection->channel()->queue_declare($queueName, true);

        return $messageCount;
    }

    /**
     * @throws Exception
     */
    public function clear(
        ?string $queue = null,
    ): int {
        $this->declare($queue);

        $queueName = $queue ?? $this->defaultQueue;

        return $this->connection->channel()->queue_purge($queueName);
    }

    /**
     * @throws Exception
     */
    public function delete(
        string $jobId,
    ): bool {
        if (!isset($this->deliveryTags[$jobId])) {
            return false;
        }

        $this->connection->channel()->basic_ack($this->deliveryTags[$jobId]);
        $this->forget($jobId);

        return true;
    }

    /**
     * Republish the given job (its attempts, exceptions and other state as the worker left them),
     * then acknowledge the original message.
     *
     * The retry is published first and confirmed by the broker (publisher confirms) before the
     * original is acked, so a failed publish or a crash in between can duplicate the job but never
     * lose it. If the broker nacks the retry, the original is requeued and a RabbitmqException is thrown.
     *
     * @throws Exception|InvalidDurationException
     */
    public function release(
        JobInterface $job,
        ?Duration $delay = null,
    ): bool {
        $jobId = $job->id;

        if (
            $jobId === null
            || !isset($this->deliveryTags[$jobId])
        ) {
            return false;
        }

        $deliveryTag = $this->deliveryTags[$jobId];
        $channel = $this->connection->channel();
        $queueName = $this->queueNames[$jobId];

        $updatedBody = $this->jobEnvelope->wrap($job->serialize());

        $this->enableConfirms($channel);
        $this->publishNacked = false;

        if (
            $delay === null
            || $delay == Duration::fromSeconds(0)
        ) {
            $message = new AMQPMessage(
                $updatedBody,
                [
                    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    'application_headers' => new AMQPTable(['job_id' => $jobId]),
                ],
            );

            $channel->basic_publish(
                $message,
                $this->exchangeConfig->name,
                $this->resolveRoutingKey($queueName),
            );
        } else {
            $this->publishDelayed($queueName, $delay, $updatedBody, $jobId);
        }

        $channel->wait_for_pending_acks(self::CONFIRM_TIMEOUT_SECONDS);

        if ($this->publishNacked) {
            $channel->basic_nack($deliveryTag, requeue: true);
            $this->forget($jobId);

            throw RabbitmqException::republishNotConfirmed(jobId: $jobId, queue: $queueName);
        }

        $channel->basic_ack($deliveryTag);
        $this->forget($jobId);

        return true;
    }

    /**
     * Turn a popped message into its job and job ID.
     *
     * @return array{0: JobInterface, 1: string}
     *
     * @throws SerializationException|RabbitmqException
     */
    private function decodeMessage(
        AMQPMessage $message,
        string $queueName,
    ): array {
        $headers = $message->has('application_headers') ? $message->get('application_headers') : null;

        if (!$headers instanceof AMQPTable) {
            throw RabbitmqException::malformedMessage(
                queue: $queueName,
                reason: 'it has no application_headers table',
            );
        }

        $jobId = $headers->getNativeData()['job_id'] ?? null;

        if (
            !is_string($jobId)
            || $jobId === ''
        ) {
            throw RabbitmqException::malformedMessage(
                queue: $queueName,
                reason: 'its job_id header is missing or not a non-empty string',
            );
        }

        $job = unserialize($this->jobEnvelope->verifyAndUnwrap($message->getBody()));

        if (!$job instanceof JobInterface) {
            throw RabbitmqException::malformedMessage(
                queue: $queueName,
                reason: 'its payload is not a serialized ' . JobInterface::class,
            );
        }

        $job->setId($jobId);

        return [$job, $jobId];
    }

    /**
     * Reject a message that cannot be decoded, without requeueing it, and log why.
     *
     * An empty or malformed key is a configuration error, not a bad message: pop() checks it before
     * it takes a message, so no queued job is dropped because of the key.
     *
     * @throws Exception
     */
    private function rejectUndecodableMessage(
        AMQPChannel $channel,
        AMQPMessage $message,
        string $queueName,
        SerializationException|RabbitmqException $reason,
    ): void {
        $channel->basic_reject($message->getDeliveryTag(), false);

        error_log(sprintf(
            "[marko/queue-rabbitmq] Rejected message %d on queue '%s' without requeue"
                . ' (dead-lettered if the queue has a dead-letter exchange): %s %s',
            $message->getDeliveryTag(),
            $queueName,
            $reason->getMessage(),
            $reason->getContext(),
        ));
    }

    /**
     * Put the channel in publisher-confirm mode once, recording any message the broker nacks.
     */
    private function enableConfirms(
        AMQPChannel $channel,
    ): void {
        if ($this->confirmsEnabled) {
            return;
        }

        $channel->set_ack_handler(static function (): void {});
        $channel->set_nack_handler(function (): void {
            $this->publishNacked = true;
        });
        $channel->confirm_select();

        $this->confirmsEnabled = true;
    }

    /**
     * Drop everything tracked for a job once its message has been acked or requeued.
     */
    private function forget(
        string $jobId,
    ): void {
        unset($this->deliveryTags[$jobId], $this->queueNames[$jobId]);
    }

    /**
     * @throws Exception
     */
    private function declare(
        ?string $queue = null,
    ): void {
        $queueName = $queue ?? $this->defaultQueue;

        if (isset($this->declaredQueues[$queueName])) {
            return;
        }

        $channel = $this->connection->channel();

        if (!$this->exchangeDeclared) {
            $channel->exchange_declare(
                $this->exchangeConfig->name,
                $this->exchangeConfig->type->value,
                durable: $this->exchangeConfig->durable,
                auto_delete: $this->exchangeConfig->autoDelete,
            );

            $this->exchangeDeclared = true;
        }

        $channel->queue_declare(
            $queueName,
            durable: true,
            auto_delete: false,
        );

        $channel->queue_bind(
            $queueName,
            $this->exchangeConfig->name,
            $this->resolveRoutingKey($queueName),
        );

        $this->declaredQueues[$queueName] = true;
    }

    /**
     * Publish a job to the delay queue of its queue and delay length, `{queue}_delay_{milliseconds}`.
     *
     * RabbitMQ only expires the message at the head of a queue, so a delay queue holds one delay length:
     * the queue's message TTL is the delay and every message in it is due in the order it arrived. The
     * queue dead-letters into the target queue and removes itself a minute after its last declare.
     *
     * Two rules keep jobs from being lost:
     * - The queue is declared again for every delayed job, never remembered in $declaredQueues as declare()
     *   does, because each declare renews x-expires. A remembered queue would expire with jobs in it.
     * - x-queue-type stays classic. On a quorum queue a declare does not renew x-expires, so the queue would
     *   be removed with jobs in it on a vhost whose default queue type is quorum.
     *
     * @throws Exception|InvalidDurationException
     */
    private function publishDelayed(
        string $queueName,
        Duration $delay,
        string $body,
        string $jobId,
    ): void {
        $milliseconds = Durations::toMilliseconds($delay);
        $delayQueue = $queueName . '_delay_' . $milliseconds;
        $channel = $this->connection->channel();

        $channel->queue_declare(
            $delayQueue,
            durable: true,
            auto_delete: false,
            arguments: new AMQPTable([
                'x-queue-type' => 'classic',
                'x-dead-letter-exchange' => $this->exchangeConfig->name,
                'x-dead-letter-routing-key' => $queueName,
                'x-message-ttl' => $milliseconds,
                'x-expires' => $milliseconds + self::DELAY_QUEUE_GRACE_MILLISECONDS,
            ]),
        );

        $message = new AMQPMessage(
            $body,
            [
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'application_headers' => new AMQPTable(['job_id' => $jobId]),
            ],
        );

        $channel->basic_publish($message, '', $delayQueue);
    }

    private function resolveRoutingKey(
        string $queueName,
    ): string {
        return match ($this->exchangeConfig->type) {
            ExchangeType::Direct, ExchangeType::Topic => $queueName,
            ExchangeType::Fanout, ExchangeType::Headers => '',
        };
    }
}
