<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Unit;

use Marko\Core\Container\Container;
use Marko\Mail\Message;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationClaimStoreInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Exceptions\NotificationException;
use Marko\Notification\NotificationManager;
use Marko\Notification\NotificationSender;
use Marko\Notification\Tests\Fixtures\InMemoryClaimStore;
use Marko\Notification\Tests\Fixtures\OnceNotification;
use Marko\Notification\Tests\Fixtures\RecordingBatchChannel;
use Marko\Notification\Tests\Fixtures\RecordingChannel;
use Marko\Notification\Tests\Fixtures\StoredNotifiable;
use Marko\Queue\JobRunner;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeQueue;
use RuntimeException;

readonly class OnceOrdinaryNotification implements NotificationInterface
{
    public function channels(
        NotifiableInterface $notifiable,
    ): array {
        return ['mail'];
    }

    public function toMail(
        NotifiableInterface $notifiable,
    ): Message {
        return Message::create();
    }

    public function toDatabase(
        NotifiableInterface $notifiable,
    ): array {
        return [];
    }
}

function onceManager(
    RecordingChannel $mail,
    RecordingChannel $database,
): NotificationManager {
    $manager = new NotificationManager();
    $manager->register('mail', $mail);
    $manager->register('database', $database);

    return $manager;
}

/**
 * Run every pushed job, the way a worker does.
 */
function onceRunJobs(
    FakeQueue $queue,
    NotificationSender $sender,
): void {
    $container = new Container();
    $container->instance(NotificationSender::class, $sender);
    $runner = new JobRunner($container, new FakeEventDispatcher());

    foreach ($queue->pushed as $entry) {
        $runner->run($entry['job'], 'default');
    }
}

it('delivers a once notification once per channel when it is sent twice', function (): void {
    $mail = new RecordingChannel();
    $database = new RecordingChannel();
    $sender = new NotificationSender(
        onceManager($mail, $database),
        notificationClaimStore: new InMemoryClaimStore(),
    );
    $notification = new OnceNotification('order-shipped:42', ['mail', 'database']);
    $notifiable = new StoredNotifiable(1);

    $sender->send($notifiable, $notification);
    $sender->send($notifiable, $notification);

    expect($mail->delivered)->toBe([1])
        ->and($database->delivered)->toBe([1]);
});

it('delivers a once notification queued twice once per channel', function (): void {
    $mail = new RecordingChannel();
    $database = new RecordingChannel();
    $queue = new FakeQueue();
    $sender = new NotificationSender(
        onceManager($mail, $database),
        $queue,
        notificationClaimStore: new InMemoryClaimStore(),
    );
    $notification = new OnceNotification('order-shipped:42', ['mail', 'database']);
    $notifiable = new StoredNotifiable(1);

    $sender->queue($notifiable, $notification);
    $sender->queue($notifiable, $notification);
    onceRunJobs($queue, $sender);

    expect($queue->pushed)->toHaveCount(4)
        ->and($mail->delivered)->toBe([1])
        ->and($database->delivered)->toBe([1]);
});

it(
    'throws naming NotificationClaimStoreInterface when a once notification is sent without a claim store',
    function (): void {
        $mail = new RecordingChannel();
        $sender = new NotificationSender(onceManager($mail, new RecordingChannel()));
        $notification = new OnceNotification('order-shipped:42', ['mail']);

        $thrown = null;

        try {
            $sender->send(new StoredNotifiable(1), $notification);
        } catch (NotificationException $e) {
            $thrown = $e;
        }

        expect($thrown)->toBeInstanceOf(NotificationException::class)
            ->and($thrown?->getMessage())
            ->toContain(NotificationClaimStoreInterface::class)
            ->toContain(OnceNotification::class)
            ->and($thrown?->getSuggestion())->toContain('composer require marko/notification-database')
            ->and($mail->delivered)->toBeEmpty();
    },
);

it('throws and queues nothing when a once notification is queued without a claim store', function (): void {
    $queue = new FakeQueue();
    $sender = new NotificationSender(onceManager(new RecordingChannel(), new RecordingChannel()), $queue);

    expect(fn () => $sender->queue(new StoredNotifiable(1), new OnceNotification('order-shipped:42', ['mail'])))
        ->toThrow(NotificationException::class, NotificationClaimStoreInterface::class)
        ->and($queue->pushed)->toBeEmpty();
});

it('releases the claim when the send fails so a retry delivers', function (): void {
    $mail = new RecordingChannel();
    $mail->failNext = true;
    $store = new InMemoryClaimStore();
    $sender = new NotificationSender(onceManager($mail, new RecordingChannel()), notificationClaimStore: $store);
    $notification = new OnceNotification('order-shipped:42', ['mail']);
    $notifiable = new StoredNotifiable(1);

    expect(fn () => $sender->send($notifiable, $notification))
        ->toThrow(NotificationException::class, "Notification delivery failed on channel 'mail'.")
        ->and($store->claims)->toBeEmpty();

    $sender->send($notifiable, $notification);

    expect($mail->delivered)->toBe([1]);
});

it('does not repeat the channels that were delivered when a failed send is repeated', function (): void {
    $mail = new RecordingChannel();
    $database = new RecordingChannel();
    $database->failNext = true;
    $sender = new NotificationSender(
        onceManager($mail, $database),
        notificationClaimStore: new InMemoryClaimStore(),
    );
    $notification = new OnceNotification('order-shipped:42', ['mail', 'database']);
    $notifiable = new StoredNotifiable(1);

    expect(fn () => $sender->send($notifiable, $notification))
        ->toThrow(NotificationException::class);

    $sender->send($notifiable, $notification);

    expect($mail->delivered)->toBe([1])
        ->and($database->delivered)->toBe([1]);
});

it('delivers again for another key, another notifiable and another channel', function (): void {
    $mail = new RecordingChannel();
    $database = new RecordingChannel();
    $sender = new NotificationSender(
        onceManager($mail, $database),
        notificationClaimStore: new InMemoryClaimStore(),
    );
    $first = new StoredNotifiable(1);
    $second = new StoredNotifiable(2);

    $sender->send($first, new OnceNotification('order-shipped:42', ['mail']));
    $sender->send($first, new OnceNotification('order-shipped:43', ['mail']));
    $sender->send($second, new OnceNotification('order-shipped:42', ['mail']));

    expect($mail->delivered)->toBe([1, 1, 2])
        ->and($database->delivered)->toBeEmpty();

    $sender->send($first, new OnceNotification('order-shipped:42', ['database']));

    expect($database->delivered)->toBe([1]);
});

it('takes no claim when the channel cannot be built', function (): void {
    $store = new InMemoryClaimStore();
    $manager = new NotificationManager();
    $manager->register('mail', function (): never {
        throw new RuntimeException('The mail channel cannot be built');
    });
    $sender = new NotificationSender($manager, notificationClaimStore: $store);

    expect(fn () => $sender->send(new StoredNotifiable(1), new OnceNotification('order-shipped:42', ['mail'])))
        ->toThrow(RuntimeException::class, 'The mail channel cannot be built')
        ->and($store->calls)->toBeEmpty();
});

it('never asks the claim store about an ordinary notification', function (): void {
    $mail = new RecordingChannel();
    $store = new InMemoryClaimStore();
    $queue = new FakeQueue();
    $sender = new NotificationSender(
        onceManager($mail, new RecordingChannel()),
        $queue,
        notificationClaimStore: $store,
    );
    $notification = new OnceOrdinaryNotification();
    $notifiable = new StoredNotifiable(1);

    $sender->send($notifiable, $notification);
    $sender->send($notifiable, $notification);
    $sender->queue($notifiable, $notification);
    onceRunJobs($queue, $sender);

    expect($mail->delivered)->toBe([1, 1, 1])
        ->and($store->calls)->toBeEmpty();
});

it('sends a batch only to the recipients that were not claimed yet', function (): void {
    $database = new RecordingBatchChannel();
    $sender = new NotificationSender(
        onceManager(new RecordingChannel(), $database),
        notificationClaimStore: new InMemoryClaimStore(),
    );
    $notification = new OnceNotification('order-shipped:42', ['database']);

    $sender->send(new StoredNotifiable(1), $notification);
    $sender->send([new StoredNotifiable(1), new StoredNotifiable(2), new StoredNotifiable(3)], $notification);
    $sender->send([new StoredNotifiable(2), new StoredNotifiable(3)], $notification);

    expect($database->delivered)->toBe([1, 2, 3])
        ->and($database->batches)->toBe([[2, 3]]);
});

it('releases every claim of a batch that fails', function (): void {
    $database = new RecordingBatchChannel();
    $database->failNext = true;
    $store = new InMemoryClaimStore();
    $sender = new NotificationSender(onceManager(new RecordingChannel(), $database), notificationClaimStore: $store);
    $notification = new OnceNotification('order-shipped:42', ['database']);
    $recipients = [new StoredNotifiable(1), new StoredNotifiable(2)];

    expect(fn () => $sender->send($recipients, $notification))
        ->toThrow(NotificationException::class, "Notification delivery failed on channel 'database'.")
        ->and($store->claims)->toBeEmpty();

    $sender->send($recipients, $notification);

    expect($database->batches)->toBe([[1, 2]]);
});

it('releases the claims already taken when claiming for a batch fails halfway', function (): void {
    $database = new RecordingBatchChannel();
    $store = new InMemoryClaimStore();
    $store->failClaimForId = '2';
    $sender = new NotificationSender(onceManager(new RecordingChannel(), $database), notificationClaimStore: $store);
    $notification = new OnceNotification('order-shipped:42', ['database']);
    $recipients = [new StoredNotifiable(1), new StoredNotifiable(2), new StoredNotifiable(3)];

    expect(fn () => $sender->send($recipients, $notification))
        ->toThrow(RuntimeException::class, 'Claim store is down')
        ->and($store->claims)->toBeEmpty()
        ->and($database->delivered)->toBeEmpty();

    $store->failClaimForId = null;
    $sender->send($recipients, $notification);

    expect($database->batches)->toBe([[1, 2, 3]]);
});

it('throws with the send error as previous when a claim cannot be released', function (): void {
    $mail = new RecordingChannel();
    $mail->failNext = true;
    $store = new InMemoryClaimStore();
    $store->failNextRelease = true;
    $sender = new NotificationSender(onceManager($mail, new RecordingChannel()), notificationClaimStore: $store);

    $thrown = null;

    try {
        $sender->send(new StoredNotifiable(1), new OnceNotification('order-shipped:42', ['mail']));
    } catch (NotificationException $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(NotificationException::class)
        ->and($thrown?->getMessage())->toContain('mail')->toContain('order-shipped:42')
        ->and($thrown?->getContext())->toContain('Notification delivery failed')->toContain('Release failed')
        ->and($thrown?->getSuggestion())->toContain('until the claim is deleted or expires')
        ->and($thrown?->getPrevious())->toBeInstanceOf(NotificationException::class)
        ->and($thrown?->getPrevious()?->getMessage())->toBe("Notification delivery failed on channel 'mail'.")
        ->and($store->claims)->toHaveCount(1);
});

it('releases the other claims of a batch when one claim cannot be released', function (): void {
    $database = new RecordingBatchChannel();
    $database->failNext = true;
    $store = new InMemoryClaimStore();
    $store->failNextRelease = true;
    $sender = new NotificationSender(onceManager(new RecordingChannel(), $database), notificationClaimStore: $store);

    expect(fn () => $sender->send(
        [new StoredNotifiable(1), new StoredNotifiable(2)],
        new OnceNotification('order-shipped:42', ['database']),
    ))->toThrow(NotificationException::class, 'could not be released')
        ->and($store->calls)->toHaveCount(4)
        ->and($store->claims)->toHaveCount(1);
});

it('rejects an empty once key', function (): void {
    $mail = new RecordingChannel();
    $store = new InMemoryClaimStore();
    $sender = new NotificationSender(onceManager($mail, new RecordingChannel()), notificationClaimStore: $store);

    expect(fn () => $sender->send(new StoredNotifiable(1), new OnceNotification('', ['mail'])))
        ->toThrow(NotificationException::class, OnceNotification::class)
        ->and($store->calls)->toBeEmpty()
        ->and($mail->delivered)->toBeEmpty();
});
