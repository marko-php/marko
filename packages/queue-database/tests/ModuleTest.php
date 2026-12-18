<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Id\RandomUuidGenerator;
use Marko\Core\Id\UuidGeneratorInterface;
use Marko\Core\Module\ModuleManifest;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\Query\QueryBuilderFactoryInterface;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Queue\Database\DatabaseFailedJobRepository;
use Marko\Queue\Database\DatabaseQueue;
use Marko\Queue\Database\Tests\Fixtures\SqliteConnection;
use Marko\Queue\Database\Tests\Fixtures\TestJob;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\QueueInterface;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;
use Psr\Clock\ClockInterface;
use Time\Duration;

/**
 * Build a container wired with the queue-database module bindings, plus the marko/queue bindings
 * (the failed-job handler and job runner) that every app using a queue driver also has.
 */
function queueDatabaseModuleContainer(
    SqliteConnection $connection,
    array $queueConfig = [],
): Container {
    $container = new Container();
    $container->bind(UuidGeneratorInterface::class, RandomUuidGenerator::class);
    $container->instance(ContainerInterface::class, $container);
    $container->instance(EventDispatcherInterface::class, new FakeEventDispatcher());
    $container->instance(ConnectionInterface::class, $connection);
    $container->instance(
        QueryBuilderFactoryInterface::class,
        new PgSqlQueryBuilderFactory($connection, new Container()),
    );
    $container->instance(ClockInterface::class, new FakeClock());
    $container->instance(LoggerInterface::class, new FakeLogger());
    $container->instance(DatabaseTimezoneConfig::class, DatabaseTimezoneConfig::fromName('UTC'));
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'encryption.key' => 'module-test-key',
        'encryption.previous_keys' => [],
        'encryption.cipher' => 'aes-256-gcm',
        'encryption.aad_fallback' => true,
        'queue.driver' => 'database',
        'queue.queue' => 'default',
        'queue.retry_after' => 90,
        'queue.max_attempts' => 3,
        ...$queueConfig,
    ]));

    $queueModule = require dirname(__DIR__, 2) . '/queue/module.php';
    $module = require dirname(__DIR__) . '/module.php';

    $registry = new BindingRegistry($container);

    foreach (['marko/queue' => $queueModule, 'marko/queue-database' => $module] as $name => $definition) {
        $registry->registerModule(new ModuleManifest(
            name: $name,
            version: '1.0.0',
            bindings: $definition['bindings'],
            arguments: $definition['arguments'] ?? [],
            source: 'vendor',
        ));
    }

    return $container;
}

test('module.php exists with correct structure', function (): void {
    $modulePath = dirname(__DIR__) . '/module.php';

    expect(file_exists($modulePath))->toBeTrue('module.php should exist');

    $module = require $modulePath;

    expect($module)->toBeArray()
        ->and($module)->toHaveKey('bindings')
        ->and($module['bindings'])->toBeArray();
});

test('it binds QueueInterface to DatabaseQueue as a class binding', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['bindings'][QueueInterface::class])->toBe(DatabaseQueue::class);
});

test('it declares the defaultQueue, retryAfter and queueRetryAfters arguments for DatabaseQueue', function (): void {
    $module = require dirname(__DIR__) . '/module.php';

    expect($module['arguments'])->toHaveKey(DatabaseQueue::class)
        ->and(array_keys($module['arguments'][DatabaseQueue::class]))
        ->toBe(['defaultQueue', 'retryAfter', 'queueRetryAfters'])
        ->and($module['arguments'][DatabaseQueue::class]['defaultQueue'])->toBeInstanceOf(Closure::class);
});

test('it builds DatabaseQueue with the configured default queue and retry settings', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $container = queueDatabaseModuleContainer($connection, [
        'queue.queue' => 'emails',
        'queue.retry_after' => 45,
        'queue.queues' => ['emails' => ['retry_after' => 10]],
    ]);

    $queue = $container->get(QueueInterface::class);
    $id = $queue->push(new TestJob('configured'))->id;
    $row = $connection->query('SELECT queue FROM jobs WHERE id = :id', ['id' => $id])[0];

    $property = new ReflectionProperty(DatabaseQueue::class, 'retryAfter');
    $overrides = new ReflectionProperty(DatabaseQueue::class, 'queueRetryAfters');

    expect($row['queue'])->toBe('emails')
        ->and($property->getValue($queue))->toEqual(Duration::fromSeconds(45))
        ->and($overrides->getValue($queue))->toEqual(['emails' => Duration::fromSeconds(10)]);
});

test('module.php resolves QueueInterface to DatabaseQueue', function (): void {
    $container = queueDatabaseModuleContainer(SqliteConnection::withQueueTables());

    expect($container->get(QueueInterface::class))->toBeInstanceOf(DatabaseQueue::class);
});

test('module.php passes the container clock to DatabaseQueue', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $container = queueDatabaseModuleContainer($connection);
    $container->instance(ClockInterface::class, new FakeClock('2026-10-05 12:00:00+00:00'));

    $id = $container->get(QueueInterface::class)->later(Duration::fromSeconds(30), new TestJob('clocked'))->id;
    $row = $connection->query('SELECT available_at FROM jobs WHERE id = :id', ['id' => $id])[0];

    expect($row['available_at'])->toBe('2026-10-05 12:00:30');
});

test('module.php writes queue timestamps in the container database timezone', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $container = queueDatabaseModuleContainer($connection);
    $container->instance(ClockInterface::class, new FakeClock('2026-10-05 12:00:00+00:00'));
    $container->instance(DatabaseTimezoneConfig::class, DatabaseTimezoneConfig::fromName('Europe/Berlin'));

    $id = $container->get(QueueInterface::class)->later(Duration::fromSeconds(30), new TestJob('zoned'))->id;
    $row = $connection->query('SELECT available_at FROM jobs WHERE id = :id', ['id' => $id])[0];

    expect($row['available_at'])->toBe('2026-10-05 14:00:30');
});

test('module.php binds FailedJobRepositoryInterface', function (): void {
    $modulePath = dirname(__DIR__) . '/module.php';
    $module = require $modulePath;

    expect($module['bindings'])->toHaveKey(FailedJobRepositoryInterface::class)
        ->and($module['bindings'][FailedJobRepositoryInterface::class])->toBe(
            DatabaseFailedJobRepository::class,
        );
});

test('module factory pushes to the configured queue.queue name', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $queue = queueDatabaseModuleContainer($connection, ['queue.queue' => 'high'])->get(QueueInterface::class);

    $queue->push(new TestJob());

    expect($connection->query('SELECT queue FROM jobs')[0]['queue'])->toBe('high')
        ->and($queue->pop())->not->toBeNull();
});

test('module factory reclaims reservations after the configured queue.retry_after', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $queue = queueDatabaseModuleContainer($connection, ['queue.retry_after' => 30])->get(QueueInterface::class);
    $id = $queue->push(new TestJob())->id;
    $queue->pop();

    $reservedAt = fn (int $secondsAgo) => $connection->execute(
        'UPDATE jobs SET reserved_at = :reserved_at WHERE id = :id',
        ['reserved_at' => new DateTimeImmutable("-$secondsAgo seconds")->format('Y-m-d H:i:s'), 'id' => $id],
    );

    $reservedAt(20);
    expect($queue->pop())->toBeNull();

    $reservedAt(40);
    expect($queue->pop()?->id)->toBe($id);
});

test('module factory reclaims reservations after a queue\'s own queue.queues retry_after', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $queue = queueDatabaseModuleContainer($connection, [
        'queue.retry_after' => 30,
        'queue.queues' => ['engine' => ['retry_after' => 3900]],
    ])->get(QueueInterface::class);
    $id = $queue->push(new TestJob(), 'engine')->id;
    $queue->pop('engine');

    $reservedAt = fn (int $secondsAgo) => $connection->execute(
        'UPDATE jobs SET reserved_at = :reserved_at WHERE id = :id',
        ['reserved_at' => new DateTimeImmutable("-$secondsAgo seconds")->format('Y-m-d H:i:s'), 'id' => $id],
    );

    $reservedAt(40);
    expect($queue->pop('engine'))->toBeNull();

    $reservedAt(4000);
    expect($queue->pop('engine')?->id)->toBe($id);
});

test('module factory fails crash-exhausted jobs at the configured queue.max_attempts', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $queue = queueDatabaseModuleContainer($connection, ['queue.max_attempts' => 1])->get(QueueInterface::class);
    $id = $queue->push(new TestJob())->id;
    $queue->pop();
    $connection->execute(
        'UPDATE jobs SET reserved_at = :reserved_at WHERE id = :id',
        ['reserved_at' => new DateTimeImmutable('-1 day')->format('Y-m-d H:i:s'), 'id' => $id],
    );

    expect($queue->pop())->toBeNull()
        ->and((int) $connection->query('SELECT COUNT(*) AS count FROM failed_jobs')[0]['count'])->toBe(1);
});

test('module factory builds the reservation query with the bound query builder factory', function (): void {
    $connection = SqliteConnection::withQueueTables();
    $queue = queueDatabaseModuleContainer($connection)->get(QueueInterface::class);
    $queue->push(new TestJob());

    $queue->pop();

    expect($connection->lockClauses)->toBe(['FOR UPDATE SKIP LOCKED']);
});
