<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Unit;

use Marko\Core\Container\Container;
use Marko\Mail\Message;
use Marko\Notification\Contracts\BatchChannelInterface;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Exceptions\NotificationException;
use Marko\Notification\Job\SendNotificationJob;
use Marko\Notification\NotificationManager;
use Marko\Notification\NotificationSender;
use Marko\Notification\Tests\Fixtures\StoredNotifiable;
use Marko\Queue\Job;
use Marko\Queue\JobRunner;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeQueue;
use RuntimeException;
use Throwable;

/**
 * What the recording channels saw, and which deliveries they are told to refuse once.
 */
class QueueRetryLog
{
    /** @var list<string> */
    public array $sent = [];

    /** @var list<string> */
    public array $failOnce = [];

    public function record(
        string $delivery,
    ): void {
        $position = array_search($delivery, $this->failOnce, true);

        if ($position !== false) {
            unset($this->failOnce[$position]);

            throw new RuntimeException("Delivery $delivery failed");
        }

        $this->sent[] = $delivery;
    }
}

readonly class QueueRetryChannel implements ChannelInterface
{
    public function __construct(
        protected string $name,
        protected QueueRetryLog $log,
    ) {}

    public function send(
        NotifiableInterface $notifiable,
        NotificationInterface $notification,
    ): void {
        $this->log->record("$this->name:" . $notifiable->getNotifiableId());
    }
}

readonly class QueueRetryBatchChannel extends QueueRetryChannel implements BatchChannelInterface
{
    public function sendMany(
        array $notifiables,
        NotificationInterface $notification,
    ): void {
        $ids = array_map(
            fn (NotifiableInterface $notifiable): string|int => $notifiable->getNotifiableId(),
            $notifiables,
        );

        $this->log->record("$this->name:" . implode(',', $ids));
    }
}

class QueueRetryNotification implements NotificationInterface
{
    /**
     * @param array<string> $channelNames
     */
    public function __construct(
        public array $channelNames,
    ) {}

    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return $this->channelNames;
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return new Message();
    }

    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return [];
    }
}

function queueRetryManager(
    QueueRetryLog $log,
    bool $databaseSendsInBatches = false,
): NotificationManager {
    $manager = new NotificationManager();
    $manager->register('mail', new QueueRetryChannel('mail', $log));
    $manager->register(
        'database',
        $databaseSendsInBatches
            ? new QueueRetryBatchChannel('database', $log)
            : new QueueRetryChannel('database', $log),
    );

    return $manager;
}

/**
 * @return list<SendNotificationJob>
 */
function queueRetryJobs(
    FakeQueue $queue,
): array {
    return array_map(
        fn (array $entry): SendNotificationJob => $entry['job'],
        $queue->pushed,
    );
}

/**
 * Run every pushed job once, then run the ones that threw again after a round trip through serialize(),
 * as a queue retry does.
 */
function queueRetryRunJobs(
    FakeQueue $queue,
    NotificationSender $sender,
): void {
    $container = new Container();
    $container->instance(NotificationSender::class, $sender);
    $runner = new JobRunner($container, new FakeEventDispatcher());

    $failed = [];

    foreach (queueRetryJobs($queue) as $job) {
        try {
            $runner->run($job, 'default');
        } catch (Throwable) {
            $failed[] = $job;
        }
    }

    foreach ($failed as $job) {
        $runner->run(Job::unserialize($job->serialize()), 'default');
    }
}

it('does not resend the other channels when one channel of a queued send fails and is retried', function (): void {
    $log = new QueueRetryLog();
    $log->failOnce = ['database:1'];
    $queue = new FakeQueue();
    $sender = new NotificationSender(queueRetryManager($log), $queue);

    $sender->queue(new StoredNotifiable(1), new QueueRetryNotification(['mail', 'database']));
    queueRetryRunJobs($queue, $sender);

    expect($log->sent)->toBe(['mail:1', 'database:1']);
});

it(
    'does not resend to the other recipients when one recipient of a queued send fails and is retried',
    function (): void {
        $log = new QueueRetryLog();
        $log->failOnce = ['mail:2'];
        $queue = new FakeQueue();
        $sender = new NotificationSender(queueRetryManager($log), $queue);

        $sender->queue(
            [new StoredNotifiable(1), new StoredNotifiable(2)],
            new QueueRetryNotification(['mail']),
        );
        queueRetryRunJobs($queue, $sender);

        expect($log->sent)->toBe(['mail:1', 'mail:2']);
    },
);

it('queues one job per channel and recipient', function (): void {
    $queue = new FakeQueue();
    $sender = new NotificationSender(queueRetryManager(new QueueRetryLog()), $queue);
    $first = new StoredNotifiable(1);
    $second = new StoredNotifiable(2);

    $sender->queue([$first, $second], new QueueRetryNotification(['mail', 'database']));
    $jobs = queueRetryJobs($queue);

    expect($jobs)->toHaveCount(4)
        ->and(array_map(fn (SendNotificationJob $job): ?string => $job->channel, $jobs))
        ->toBe(['mail', 'mail', 'database', 'database'])
        ->and(array_map(fn (SendNotificationJob $job): NotifiableInterface|array => $job->notifiables, $jobs))
        ->toBe([$first, $second, $first, $second]);
});

it('queues one job for all recipients of a batch channel', function (): void {
    $queue = new FakeQueue();
    $sender = new NotificationSender(queueRetryManager(new QueueRetryLog(), databaseSendsInBatches: true), $queue);
    $first = new StoredNotifiable(1);
    $second = new StoredNotifiable(2);

    $sender->queue([$first, $second], new QueueRetryNotification(['mail', 'database']));
    $jobs = queueRetryJobs($queue);

    expect($jobs)->toHaveCount(3)
        ->and($jobs[2]->channel)->toBe('database')
        ->and($jobs[2]->notifiables)->toBe([$first, $second]);
});

it('does not build a channel registered as a closure when queueing', function (): void {
    $refuse = function (): never {
        throw new RuntimeException('A channel was built while queueing');
    };
    $manager = new NotificationManager();
    $manager->register('mail', $refuse);
    $manager->register('database', $refuse, batch: true);
    $queue = new FakeQueue();
    $sender = new NotificationSender($manager, $queue);
    $first = new StoredNotifiable(1);
    $second = new StoredNotifiable(2);

    $sender->queue([$first, $second], new QueueRetryNotification(['mail', 'database']));
    $jobs = queueRetryJobs($queue);

    expect($jobs)->toHaveCount(3)
        ->and(array_map(fn (SendNotificationJob $job): ?string => $job->channel, $jobs))
        ->toBe(['mail', 'mail', 'database'])
        ->and($jobs[2]->notifiables)->toBe([$first, $second]);
});

it('sends a queued notification on the channels it had when it was queued', function (): void {
    $log = new QueueRetryLog();
    $queue = new FakeQueue();
    $sender = new NotificationSender(queueRetryManager($log), $queue);
    $notification = new QueueRetryNotification(['mail']);

    $sender->queue(new StoredNotifiable(1), $notification);
    $notification->channelNames = ['database'];
    queueRetryRunJobs($queue, $sender);

    expect($log->sent)->toBe(['mail:1']);
});

it('throws for an unknown channel and queues nothing', function (): void {
    $queue = new FakeQueue();
    $sender = new NotificationSender(queueRetryManager(new QueueRetryLog()), $queue);

    expect(fn () => $sender->queue(new StoredNotifiable(1), new QueueRetryNotification(['mail', 'sms'])))
        ->toThrow(NotificationException::class, "Unknown notification channel 'sms'.")
        ->and($queue->pushed)->toBeEmpty();
});

it('queues nothing for a notification without channels', function (): void {
    $queue = new FakeQueue();
    $sender = new NotificationSender(queueRetryManager(new QueueRetryLog()), $queue);

    $sender->queue(new StoredNotifiable(1), new QueueRetryNotification([]));

    expect($queue->pushed)->toBeEmpty();
});
