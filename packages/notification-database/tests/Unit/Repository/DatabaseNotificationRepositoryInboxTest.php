<?php

declare(strict_types=1);

use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Notification\Contracts\NotifiableInterface;
use Marko\Notification\Database\Entity\DatabaseNotification;
use Marko\Notification\Database\Exceptions\InvalidLimitException;
use Marko\Notification\Database\Repository\DatabaseNotificationRepository;
use Marko\Notification\Database\Repository\ReadState;
use Marko\Notification\Database\Tests\Fixtures\SqliteNotificationConnection;
use Marko\Notification\Database\Tests\Fixtures\TestPaginationConfig;
use Marko\Pagination\Exceptions\PaginationException;
use Marko\Testing\Fake\FakeClock;

/*
 * paginate() and latest() read an inbox in pages, newest first, filtered by read state and notification type,
 * and unreadCount() counts one type, all on the real SQL of the SQLite fixture (#960).
 */

const INBOX_USER = 'App\\Entity\\User';

function inboxOwner(
    string $type,
    string|int $id,
): NotifiableInterface {
    return new readonly class ($type, $id) implements NotifiableInterface
    {
        public function __construct(
            private string $type,
            private string|int $id,
        ) {}

        public function routeNotificationFor(
            string $channel,
        ): null {
            return null;
        }

        public function getNotifiableId(): string|int
        {
            return $this->id;
        }

        public function getNotifiableType(): string
        {
            return $this->type;
        }
    };
}

function inboxRepository(
    SqliteNotificationConnection $connection,
    int $perPage = 15,
    int $maxPerPage = 100,
): DatabaseNotificationRepository {
    return new DatabaseNotificationRepository(
        $connection,
        new FakeClock(new DateTimeImmutable('2026-03-14 15:09:26', new DateTimeZone('UTC'))),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make($perPage, $maxPerPage),
    );
}

/**
 * @param array<DatabaseNotification> $notifications
 * @return array<string>
 */
function inboxIds(
    array $notifications,
): array {
    return array_map(fn (DatabaseNotification $notification): string => $notification->id, $notifications);
}

beforeEach(function (): void {
    $this->connection = new SqliteNotificationConnection();
    $this->repository = inboxRepository($this->connection);
    $this->user = inboxOwner(INBOX_USER, 1);
});

it('returns the requested page newest first with the total and last page', function (): void {
    // Inserted out of created_at order: SQLite returns insertion order when there is no ORDER BY.
    foreach ([3, 1, 5, 2, 4] as $day) {
        $this->connection->addNotification("n$day", INBOX_USER, '1', createdAt: "2026-01-0$day 00:00:00");
    }

    $first = $this->repository->paginate($this->user, 1, 2);
    $second = $this->repository->paginate($this->user, 2, 2);

    expect(inboxIds($first->items()))->toBe(['n5', 'n4'])
        ->and(inboxIds($second->items()))->toBe(['n3', 'n2'])
        ->and($first->total())->toBe(5)
        ->and($first->lastPage())->toBe(3)
        ->and($first->perPage())->toBe(2)
        ->and($second->currentPage())->toBe(2);
});

it('paginates only unread or only read notifications by read state', function (): void {
    $this->connection->addNotification('u1', INBOX_USER, '1', createdAt: '2026-01-01 00:00:00');
    $this->connection->addNotification('r1', INBOX_USER, '1', '2026-02-01 00:00:00', createdAt: '2026-01-02 00:00:00');
    $this->connection->addNotification('u2', INBOX_USER, '1', createdAt: '2026-01-03 00:00:00');
    $this->connection->addNotification('r2', INBOX_USER, '1', '2026-02-01 00:00:00', createdAt: '2026-01-04 00:00:00');
    $this->connection->addNotification('u3', INBOX_USER, '1', createdAt: '2026-01-05 00:00:00');

    $all = $this->repository->paginate($this->user);
    $unread = $this->repository->paginate($this->user, readState: ReadState::Unread);
    $read = $this->repository->paginate($this->user, readState: ReadState::Read);

    expect(inboxIds($all->items()))->toBe(['u3', 'r2', 'u2', 'r1', 'u1'])
        ->and($all->total())->toBe(5)
        ->and(inboxIds($unread->items()))->toBe(['u3', 'u2', 'u1'])
        ->and($unread->total())->toBe(3)
        ->and(inboxIds($read->items()))->toBe(['r2', 'r1'])
        ->and($read->total())->toBe(2);
});

it('keeps notifications with the same created_at on one page only', function (): void {
    // A batch send gives every row the same created_at, so only the id decides the order. Ids are inserted unsorted.
    foreach (['c', 'a', 'e', 'b', 'd'] as $id) {
        $this->connection->addNotification($id, INBOX_USER, '1');
    }

    $seen = [];

    foreach ([1, 2, 3] as $page) {
        $seen = [...$seen, ...inboxIds($this->repository->paginate($this->user, $page, 2)->items())];
    }

    expect($seen)->toBe(['e', 'd', 'c', 'b', 'a']);
});

it('filters paginate by notification type', function (): void {
    $shipped = 'App\\Notification\\OrderShipped';
    $welcome = 'App\\Notification\\Welcome';
    $this->connection->addNotification('s1', INBOX_USER, '1', type: $shipped, createdAt: '2026-01-01 00:00:00');
    $this->connection->addNotification('s2', INBOX_USER, '1', '2026-02-01 00:00:00', $shipped, '2026-01-02 00:00:00');
    $this->connection->addNotification('w1', INBOX_USER, '1', type: $welcome, createdAt: '2026-01-03 00:00:00');
    $this->connection->addNotification('w2', INBOX_USER, '1', '2026-02-01 00:00:00', $welcome, '2026-01-04 00:00:00');
    $this->connection->addNotification('s3', INBOX_USER, '1', type: $shipped, createdAt: '2026-01-05 00:00:00');

    $ofType = $this->repository->paginate($this->user, type: $shipped);
    $unreadOfType = $this->repository->paginate($this->user, readState: ReadState::Unread, type: $shipped);

    expect(inboxIds($ofType->items()))->toBe(['s3', 's2', 's1'])
        ->and($ofType->total())->toBe(3)
        ->and(inboxIds($unreadOfType->items()))->toBe(['s3', 's1'])
        ->and($unreadOfType->total())->toBe(2);
});

it('returns only the notifications of the given notifiable from paginate and latest', function (): void {
    $this->connection->addNotification('mine-1', INBOX_USER, '1', createdAt: '2026-01-01 00:00:00');
    $this->connection->addNotification('mine-2', INBOX_USER, '1', createdAt: '2026-01-02 00:00:00');
    $this->connection->addNotification('other-id', INBOX_USER, '2', createdAt: '2026-01-03 00:00:00');
    $this->connection->addNotification('other-type', 'App\\Entity\\Admin', '1', createdAt: '2026-01-04 00:00:00');

    $page = $this->repository->paginate($this->user);

    expect(inboxIds($page->items()))->toBe(['mine-2', 'mine-1'])
        ->and($page->total())->toBe(2)
        ->and(inboxIds($this->repository->latest($this->user, 10)))->toBe(['mine-2', 'mine-1']);
});

it('binds an integer notifiable id as a string in every inbox query', function (): void {
    $recorded = [];
    $connection = $this->createStub(ConnectionInterface::class);
    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");
    $connection->method('query')->willReturnCallback(function (string $sql, array $bindings) use (&$recorded): array {
        $recorded[] = $bindings;

        return str_contains($sql, 'COUNT(*)') ? [['count' => 1]] : [];
    });
    $repository = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );
    $numeric = inboxOwner(INBOX_USER, 42);

    $repository->paginate($numeric);
    $repository->latest($numeric, 5);
    $repository->unreadCount($numeric);

    expect($recorded)->toBe([
        [INBOX_USER, '42'],
        [INBOX_USER, '42'],
        [INBOX_USER, '42'],
        [INBOX_USER, '42'],
    ]);
});

it('uses the configured per page when none is given', function (): void {
    for ($number = 1; $number <= 25; $number++) {
        $this->connection->addNotification("n$number", INBOX_USER, '1');
    }
    $repository = inboxRepository($this->connection, perPage: 20);

    $page = $repository->paginate($this->user);

    expect($page->items())->toHaveCount(20)
        ->and($page->perPage())->toBe(20)
        ->and($page->lastPage())->toBe(2);
});

it('clamps per page to the configured maximum and to at least one', function (): void {
    for ($number = 1; $number <= 12; $number++) {
        $this->connection->addNotification("n$number", INBOX_USER, '1');
    }
    $repository = inboxRepository($this->connection, perPage: 50, maxPerPage: 10);

    $tooMany = $repository->paginate($this->user, perPage: 500);
    $none = $repository->paginate($this->user, perPage: 0);
    $default = $repository->paginate($this->user);

    expect($tooMany->items())->toHaveCount(10)
        ->and($tooMany->perPage())->toBe(10)
        ->and($none->items())->toHaveCount(1)
        ->and($none->perPage())->toBe(1)
        ->and($default->items())->toHaveCount(10)
        ->and($default->perPage())->toBe(10);
});

it('returns no items and the real total for a page past the last one', function (): void {
    foreach ([1, 2, 3, 4, 5] as $number) {
        $this->connection->addNotification("n$number", INBOX_USER, '1');
    }

    $past = $this->repository->paginate($this->user, 4, 2);
    $huge = $this->repository->paginate($this->user, PHP_INT_MAX, 2);

    expect($past->items())->toBeEmpty()
        ->and($past->total())->toBe(5)
        ->and($past->currentPage())->toBe(4)
        ->and($past->lastPage())->toBe(3)
        ->and($huge->items())->toBeEmpty()
        ->and($huge->total())->toBe(5)
        ->and($huge->currentPage())->toBe(PHP_INT_MAX);
});

it('skips the item query for a page past the last one', function (): void {
    $statements = [];
    $connection = $this->createStub(ConnectionInterface::class);
    $connection->method('quoteIdentifier')->willReturnCallback(fn (string $name): string => "\"$name\"");
    $connection->method('query')->willReturnCallback(function (string $sql) use (&$statements): array {
        $statements[] = $sql;

        return [['count' => 5]];
    });
    $repository = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );

    $repository->paginate($this->user, 4, 2);

    expect($statements)->toHaveCount(1)
        ->and($statements[0])->toContain('COUNT(*)');
});

it('returns an empty first page for a notifiable without notifications', function (): void {
    $this->connection->addNotification('other', INBOX_USER, '2');

    $page = $this->repository->paginate($this->user);

    expect($page->items())->toBeEmpty()
        ->and($page->total())->toBe(0)
        ->and($page->currentPage())->toBe(1)
        ->and($page->lastPage())->toBe(1)
        ->and($page->hasMorePages())->toBeFalse();
});

it('throws for a page below one before running a query', function (int $page): void {
    $connection = $this->createMock(ConnectionInterface::class);
    $connection->expects($this->never())->method('query');
    $repository = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );

    expect(fn () => $repository->paginate($this->user, $page))->toThrow(PaginationException::class);
})->with([0, -1]);

it('returns at most the given limit of latest notifications newest first', function (): void {
    // Inserted out of created_at order: SQLite returns insertion order when there is no ORDER BY.
    foreach ([3, 1, 5, 2, 4] as $day) {
        $this->connection->addNotification("n$day", INBOX_USER, '1', createdAt: "2026-01-0$day 00:00:00");
    }

    expect(inboxIds($this->repository->latest($this->user, 3)))->toBe(['n5', 'n4', 'n3'])
        ->and(inboxIds($this->repository->latest($this->user, 1)))->toBe(['n5'])
        ->and($this->repository->latest($this->user, 50))->toHaveCount(5);
});

it('filters latest by read state and notification type', function (): void {
    $shipped = 'App\\Notification\\OrderShipped';
    $welcome = 'App\\Notification\\Welcome';
    $this->connection->addNotification('s-unread', INBOX_USER, '1', type: $shipped, createdAt: '2026-01-01 00:00:00');
    $this->connection->addNotification(
        's-read',
        INBOX_USER,
        '1',
        '2026-02-01 00:00:00',
        $shipped,
        '2026-01-02 00:00:00',
    );
    $this->connection->addNotification('w-unread', INBOX_USER, '1', type: $welcome, createdAt: '2026-01-03 00:00:00');
    $this->connection->addNotification(
        'w-read',
        INBOX_USER,
        '1',
        '2026-02-01 00:00:00',
        $welcome,
        '2026-01-04 00:00:00',
    );

    expect(inboxIds($this->repository->latest($this->user, 10, ReadState::Unread)))->toBe(['w-unread', 's-unread'])
        ->and(inboxIds($this->repository->latest($this->user, 10, ReadState::Read)))->toBe(['w-read', 's-read'])
        ->and(inboxIds($this->repository->latest($this->user, 10, type: $shipped)))->toBe(['s-read', 's-unread'])
        ->and(inboxIds($this->repository->latest($this->user, 10, ReadState::Read, $welcome)))->toBe(['w-read']);
});

it('throws for a latest limit below one before running a query', function (int $limit): void {
    $connection = $this->createMock(ConnectionInterface::class);
    $connection->expects($this->never())->method('query');
    $repository = new DatabaseNotificationRepository(
        $connection,
        new FakeClock(),
        DatabaseTimezoneConfig::fromName('UTC'),
        TestPaginationConfig::make(),
    );

    expect(fn () => $repository->latest($this->user, $limit))->toThrow(InvalidLimitException::class, (string) $limit);
})->with([0, -1]);

it('counts unread notifications of one type', function (): void {
    $shipped = 'App\\Notification\\OrderShipped';
    $welcome = 'App\\Notification\\Welcome';
    $this->connection->addNotification('s1', INBOX_USER, '1', type: $shipped);
    $this->connection->addNotification('s2', INBOX_USER, '1', type: $shipped);
    $this->connection->addNotification('s-read', INBOX_USER, '1', '2026-02-01 00:00:00', $shipped);
    $this->connection->addNotification('w1', INBOX_USER, '1', type: $welcome);
    $this->connection->addNotification('w-read', INBOX_USER, '1', '2026-02-01 00:00:00', $welcome);
    $this->connection->addNotification('other-user', INBOX_USER, '2', type: $shipped);

    expect($this->repository->unreadCount($this->user, $shipped))->toBe(2)
        ->and($this->repository->unreadCount($this->user, $welcome))->toBe(1)
        ->and($this->repository->unreadCount($this->user))->toBe(3);
});
