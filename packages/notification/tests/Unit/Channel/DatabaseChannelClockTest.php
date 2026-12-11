<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Notification\Channel\DatabaseChannel;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Contracts\NotificationInterface;
use Marko\Testing\Fake\FakeClock;

test('it stores created_at in the database timezone whatever the clock timezone', function (): void {
    $capturedBindings = null;

    $connection = $this->createStub(ConnectionInterface::class);
    $connection->method('execute')
        ->willReturnCallback(function (string $sql, array $bindings) use (&$capturedBindings): int {
            $capturedBindings = $bindings;

            return 1;
        });

    $notifiable = $this->createStub(NotifiableInterface::class);
    $notifiable->method('getNotifiableType')->willReturn('App\\Entity\\User');
    $notifiable->method('getNotifiableId')->willReturn(42);

    $notification = $this->createStub(NotificationInterface::class);
    $notification->method('toDatabase')->willReturn([]);

    $channel = new DatabaseChannel(
        $connection,
        new FakeClock(new DateTimeImmutable('2026-03-14 11:09:26', new DateTimeZone('America/New_York'))),
        DatabaseTimezoneConfig::fromName('UTC'),
    );
    $channel->send($notifiable, $notification);

    expect($capturedBindings[6])->toBe('2026-03-14 15:09:26');
});

test('it stores created_at in the database timezone for batched notifications', function (): void {
    $captured = [];

    $connection = $this->createStub(ConnectionInterface::class);
    $connection->method('execute')
        ->willReturnCallback(function (string $sql, array $bindings) use (&$captured): int {
            $captured[] = $bindings;

            return 2;
        });

    $first = $this->createStub(NotifiableInterface::class);
    $first->method('getNotifiableType')->willReturn('App\\Entity\\User');
    $first->method('getNotifiableId')->willReturn(1);

    $second = $this->createStub(NotifiableInterface::class);
    $second->method('getNotifiableType')->willReturn('App\\Entity\\User');
    $second->method('getNotifiableId')->willReturn(2);

    $notification = $this->createStub(NotificationInterface::class);
    $notification->method('toDatabase')->willReturn([]);

    $channel = new DatabaseChannel(
        $connection,
        new FakeClock(new DateTimeImmutable('2026-03-14 11:09:26', new DateTimeZone('America/New_York'))),
        DatabaseTimezoneConfig::fromName('UTC'),
    );
    $channel->sendMany([$first, $second], $notification);

    expect($captured)->toHaveCount(1)
        ->and($captured[0][6])->toBe('2026-03-14 15:09:26')
        ->and($captured[0][13])->toBe('2026-03-14 15:09:26');
});
