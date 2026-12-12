<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Database\Repository\DatabaseNotificationRepository;
use Marko\Notification\Database\Repository\NotificationRepositoryInterface;
use Marko\Notification\Database\Tests\Fixtures\TestPaginationConfig;
use Marko\Testing\Fake\FakeClock;

function makeNotifiable(): NotifiableInterface
{
    return new class () implements NotifiableInterface
    {
        public function routeNotificationFor(
            string $channel,
        ): string|array|null {
            return match ($channel) {
                'mail' => 'user@example.com',
                'database' => ['type' => 'App\\Entity\\User', 'id' => 42],
                default => null,
            };
        }

        public function getNotifiableId(): int
        {
            return 42;
        }

        public function getNotifiableType(): string
        {
            return 'App\\Entity\\User';
        }
    };
}

test('it implements NotificationRepositoryInterface', function (): void {
    $reflection = new ReflectionClass(DatabaseNotificationRepository::class);

    expect($reflection->implementsInterface(NotificationRepositoryInterface::class))->toBeTrue();
});

test('it marks a single notification as read', function (): void {
    $capturedSql = null;
    $capturedBindings = null;

    $connection = $this->createMock(ConnectionInterface::class);

    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");
    $connection->expects($this->once())
        ->method('execute')
        ->willReturnCallback(function (string $sql, array $bindings) use (&$capturedSql, &$capturedBindings): int {
            $capturedSql = $sql;
            $capturedBindings = $bindings;

            return 1;
        });

    $repo = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );
    $repo->markAsRead('uuid-123');

    expect($capturedSql)->toContain('UPDATE "notifications" SET read_at')
        ->and($capturedSql)->toContain('WHERE id = ?')
        ->and($capturedBindings[1])->toBe('uuid-123');
});

test('it marks all notifications as read for a notifiable', function (): void {
    $capturedSql = null;
    $capturedBindings = null;

    $connection = $this->createMock(ConnectionInterface::class);

    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");
    $connection->expects($this->once())
        ->method('execute')
        ->willReturnCallback(function (string $sql, array $bindings) use (&$capturedSql, &$capturedBindings): int {
            $capturedSql = $sql;
            $capturedBindings = $bindings;

            return 3;
        });

    $notifiable = makeNotifiable();
    $repo = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );
    $repo->markAllAsRead($notifiable);

    expect($capturedSql)->toContain('UPDATE "notifications" SET read_at')
        ->and($capturedSql)->toContain('notifiable_type = ?')
        ->and($capturedSql)->toContain('notifiable_id = ?')
        ->and($capturedSql)->toContain('read_at IS NULL')
        ->and($capturedBindings[1])->toBe('App\\Entity\\User')
        ->and($capturedBindings[2])->toBe('42');
});

test('it deletes a single notification by id', function (): void {
    $capturedSql = null;
    $capturedBindings = null;

    $connection = $this->createMock(ConnectionInterface::class);

    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");
    $connection->expects($this->once())
        ->method('execute')
        ->willReturnCallback(function (string $sql, array $bindings) use (&$capturedSql, &$capturedBindings): int {
            $capturedSql = $sql;
            $capturedBindings = $bindings;

            return 1;
        });

    $repo = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );
    $repo->delete('uuid-456');

    expect($capturedSql)->toContain('DELETE FROM "notifications" WHERE id = ?')
        ->and($capturedBindings)->toBe(['uuid-456']);
});

test('it deletes all notifications for a notifiable', function (): void {
    $capturedSql = null;
    $capturedBindings = null;

    $connection = $this->createMock(ConnectionInterface::class);

    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");
    $connection->expects($this->once())
        ->method('execute')
        ->willReturnCallback(function (string $sql, array $bindings) use (&$capturedSql, &$capturedBindings): int {
            $capturedSql = $sql;
            $capturedBindings = $bindings;

            return 5;
        });

    $notifiable = makeNotifiable();
    $repo = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );
    $repo->deleteAll($notifiable);

    expect($capturedSql)->toContain('DELETE FROM "notifications" WHERE notifiable_type = ? AND notifiable_id = ?')
        ->and($capturedBindings)->toBe(['App\\Entity\\User', '42']);
});

test('it counts unread notifications for a notifiable', function (): void {
    $capturedSql = null;

    $connection = $this->createStub(ConnectionInterface::class);

    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");
    $connection->method('query')
        ->willReturnCallback(function (string $sql) use (&$capturedSql): array {
            $capturedSql = $sql;

            return [['count' => 7]];
        });

    $notifiable = makeNotifiable();
    $repo = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );
    $count = $repo->unreadCount($notifiable);

    expect($capturedSql)->toContain('SELECT COUNT(*)')
        ->and($capturedSql)->toContain('read_at IS NULL')
        ->and($count)->toBe(7);
});
