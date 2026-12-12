<?php

declare(strict_types=1);

namespace Marko\Queue\Rabbitmq\Tests\Fixtures;

use Marko\Queue\Rabbitmq\RabbitmqConnection;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;

/**
 * A channel that behaves like a small broker: it keeps messages per queue, hands them out with delivery
 * tags, takes them back on a nack, and keeps a message published to a delay queue there until expire()
 * dead-letters it to its queue, as the broker does when the expiration has passed.
 *
 * @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent
 */
class StoredJobBroker extends AMQPChannel
{
    /** @var array<string, list<array{body: string, properties: array<string, mixed>}>> */
    public array $queues = [];

    /** @var list<array{queue: string, expiration: ?string}> */
    public array $published = [];

    /** @var list<int> */
    public array $ackedTags = [];

    /** @var array<int, array{queue: string, body: string, properties: array<string, mixed>}> */
    private array $unacked = [];

    private int $nextDeliveryTag = 1;

    /** @noinspection PhpMissingParentConstructorInspection */
    public function __construct() {}

    /**
     * Put a message on a queue the way an earlier release left it, without recording it as published.
     *
     * @param array<string, mixed> $properties
     */
    public function seed(
        string $queue,
        string $body,
        array $properties,
    ): void {
        $this->queues[$queue][] = ['body' => $body, 'properties' => $properties];
    }

    /**
     * Dead-letter every message of a delay queue to the queue it is named after.
     */
    public function expire(
        string $delayQueue,
    ): void {
        $target = preg_replace('/_delay(_\d+)?$/', '', $delayQueue);

        foreach ($this->queues[$delayQueue] ?? [] as $message) {
            unset($message['properties']['expiration']);
            $this->queues[$target][] = $message;
        }

        $this->queues[$delayQueue] = [];
    }

    public function connection(): RabbitmqConnection
    {
        return new class ($this) extends RabbitmqConnection
        {
            public function __construct(
                private readonly StoredJobBroker $broker,
            ) {
                parent::__construct();
            }

            protected function createConnection(): AbstractConnection
            {
                /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
                return new class ($this->broker) extends AbstractConnection
                {
                    /** @noinspection PhpMissingParentConstructorInspection */
                    public function __construct(
                        private readonly AMQPChannel $channel,
                    ) {}

                    public function channel(
                        $channel_id = null,
                    ): AMQPChannel {
                        return $this->channel;
                    }

                    public function isConnected(): bool
                    {
                        return true;
                    }
                };
            }
        };
    }

    public function basic_publish(
        $msg,
        $exchange = '',
        $routing_key = '',
        $mandatory = false,
        $immediate = false,
        $ticket = null,
    ): void {
        $properties = $msg->get_properties();

        $this->published[] = [
            'queue' => $routing_key,
            'expiration' => $properties['expiration'] ?? null,
        ];
        $this->queues[$routing_key][] = ['body' => $msg->getBody(), 'properties' => $properties];
    }

    public function basic_get(
        $queue = '',
        $no_ack = false,
        $ticket = null,
    ): ?AMQPMessage {
        if (($this->queues[$queue] ?? []) === []) {
            return null;
        }

        $stored = array_shift($this->queues[$queue]);

        $deliveryTag = $this->nextDeliveryTag++;
        $this->unacked[$deliveryTag] = ['queue' => $queue] + $stored;

        $message = new AMQPMessage($stored['body'], $stored['properties']);
        $message->setDeliveryTag($deliveryTag);

        return $message;
    }

    public function basic_ack(
        $delivery_tag,
        $multiple = false,
    ): void {
        $this->settle($delivery_tag);
        $this->ackedTags[] = $delivery_tag;
    }

    public function basic_nack(
        $delivery_tag,
        $multiple = false,
        $requeue = false,
    ): void {
        $message = $this->settle($delivery_tag);

        if ($requeue) {
            $this->queues[$message['queue']][] = ['body' => $message['body'], 'properties' => $message['properties']];
        }
    }

    public function queue_declare(
        $queue = '',
        $passive = false,
        $durable = false,
        $exclusive = false,
        $auto_delete = true,
        $nowait = false,
        $arguments = [],
        $ticket = null,
    ): ?array {
        $this->queues[$queue] ??= [];

        return [$queue, count($this->queues[$queue]), 0];
    }

    public function queue_bind(
        $queue,
        $exchange,
        $routing_key = '',
        $nowait = false,
        $arguments = [],
        $ticket = null,
    ): null {
        return null;
    }

    public function exchange_declare(
        $exchange,
        $type,
        $passive = false,
        $durable = false,
        $auto_delete = true,
        $internal = false,
        $nowait = false,
        $arguments = [],
        $ticket = null,
    ): null {
        return null;
    }

    public function confirm_select(
        $nowait = false,
    ): null {
        return null;
    }

    public function set_ack_handler(
        $callback,
    ): void {}

    public function set_nack_handler(
        $callback,
    ): void {}

    public function wait_for_pending_acks(
        $timeout = 0,
    ): void {}

    /**
     * @return array{queue: string, body: string, properties: array<string, mixed>}
     */
    private function settle(
        int $deliveryTag,
    ): array {
        if (!isset($this->unacked[$deliveryTag])) {
            throw new RuntimeException("PRECONDITION_FAILED - unknown delivery tag $deliveryTag");
        }

        $message = $this->unacked[$deliveryTag];
        unset($this->unacked[$deliveryTag]);

        return $message;
    }
}
