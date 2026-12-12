<?php

declare(strict_types=1);

use Marko\Notification\Contracts\BatchChannelInterface;
use Marko\Notification\Contracts\ChannelInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Notification\Exceptions\NotificationException;
use Marko\Notification\NotificationManager;
use Marko\Notification\NotificationSender;

test('it registers a channel by name', function (): void {
    $manager = new NotificationManager();
    $channel = $this->createStub(ChannelInterface::class);

    $manager->register('mail', $channel);

    expect($manager->hasChannel('mail'))->toBeTrue();
});

test('it resolves a registered channel by name', function (): void {
    $manager = new NotificationManager();
    $channel = $this->createStub(ChannelInterface::class);

    $manager->register('mail', $channel);

    expect($manager->channel('mail'))->toBe($channel);
});

test('it throws NotificationException for unknown channel name', function (): void {
    $manager = new NotificationManager();

    $manager->channel('sms');
})->throws(NotificationException::class, "Unknown notification channel 'sms'.");

test('it reports whether a channel is registered via hasChannel', function (): void {
    $manager = new NotificationManager();
    $channel = $this->createStub(ChannelInterface::class);

    expect($manager->hasChannel('mail'))->toBeFalse();

    $manager->register('mail', $channel);

    expect($manager->hasChannel('mail'))->toBeTrue()
        ->and($manager->hasChannel('database'))->toBeFalse();
});

test('it returns all registered channel names', function (): void {
    $manager = new NotificationManager();
    $mailChannel = $this->createStub(ChannelInterface::class);
    $dbChannel = $this->createStub(ChannelInterface::class);

    expect($manager->getRegisteredChannels())->toBeEmpty();

    $manager->register('mail', $mailChannel);
    $manager->register('database', $dbChannel);

    expect($manager->getRegisteredChannels())->toBe(['mail', 'database']);
});

test('it replaces channel when registering same name twice', function (): void {
    $manager = new NotificationManager();
    $channelA = $this->createStub(ChannelInterface::class);
    $channelB = $this->createStub(ChannelInterface::class);

    $manager->register('mail', $channelA);
    $manager->register('mail', $channelB);

    expect($manager->channel('mail'))->toBe($channelB)
        ->and($manager->getRegisteredChannels())->toBe(['mail']);
});

test('it resolves a closure-registered channel again for each send', function (): void {
    $manager = new NotificationManager();
    $calls = 0;
    $manager->register('counted', function () use (&$calls): ChannelInterface {
        $calls++;

        return $this->createStub(ChannelInterface::class);
    });
    $sender = new NotificationSender($manager);
    $notification = $this->createStub(NotificationInterface::class);
    $notification->method('channels')->willReturn(['counted']);
    $notifiable = $this->createStub(NotifiableInterface::class);

    $sender->send($notifiable, $notification);
    $sender->send($notifiable, $notification);

    expect($calls)->toBe(2);

    $sender->send([$notifiable, $notifiable], $notification);

    expect($calls)->toBe(3);
});

test('it knows a batch channel registered as an object without a flag', function (): void {
    $manager = new NotificationManager();
    $manager->register('batched', $this->createStubForIntersectionOfInterfaces([
        ChannelInterface::class,
        BatchChannelInterface::class,
    ]));
    $manager->register('single', $this->createStub(ChannelInterface::class));

    expect($manager->isBatchChannel('batched'))->toBeTrue()
        ->and($manager->isBatchChannel('single'))->toBeFalse();

    $manager->register('batched', $this->createStub(ChannelInterface::class));

    expect($manager->isBatchChannel('batched'))->toBeFalse();
});

test('it takes the batch flag of a channel registered as a closure without calling the closure', function (): void {
    $manager = new NotificationManager();
    $called = false;
    $closure = function () use (&$called): never {
        $called = true;

        throw new RuntimeException('The closure must not be called');
    };
    $manager->register('batched', $closure, batch: true);
    $manager->register('single', $closure);

    expect($manager->isBatchChannel('batched'))->toBeTrue()
        ->and($manager->isBatchChannel('single'))->toBeFalse()
        ->and($called)->toBeFalse();
});

test('it throws when a channel registered as batch does not implement BatchChannelInterface', function (): void {
    $manager = new NotificationManager();
    $manager->register('flagged', $this->createStub(ChannelInterface::class), batch: true);

    $exception = null;

    try {
        $manager->channel('flagged');
    } catch (NotificationException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(NotificationException::class)
        ->and($exception->getMessage())
        ->toContain("'flagged'")
        ->toContain('BatchChannelInterface')
        ->and($exception->getSuggestion())->toContain('batch: true');
});

test('it throws NotificationException when asked whether an unknown channel sends in batches', function (): void {
    $manager = new NotificationManager();

    $manager->isBatchChannel('sms');
})->throws(NotificationException::class, "Unknown notification channel 'sms'.");
