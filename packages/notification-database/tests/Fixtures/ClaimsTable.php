<?php

declare(strict_types=1);

namespace Marko\Notification\Database\Tests\Fixtures;

use DateTimeImmutable;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Diff\SqlGeneratorInterface;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\SchemaBuilder;
use Marko\Database\Exceptions\ConfigurationException;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Schema\Table;
use Marko\Notification\Database\Claim\DatabaseNotificationClaimStore;
use Marko\Notification\Database\Config\NotificationDatabaseConfig;
use Marko\Notification\Database\Entity\NotificationClaim;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use ReflectionException;

/**
 * Builds the notification_claims table the way db:migrate does (from the NotificationClaim entity, through the
 * driver's generator), and a store on a controllable clock, so the same tests can run on every driver.
 */
class ClaimsTable
{
    public const string START = '2026-03-01 12:00:00';

    public static function drop(
        ConnectionInterface $connection,
    ): void {
        $connection->execute('DROP TABLE IF EXISTS ' . $connection->quoteIdentifier('notification_claims'));
    }

    /**
     * @throws EntityException
     */
    public static function create(
        ConnectionInterface $connection,
        SqlGeneratorInterface $generator,
    ): void {
        $table = new SchemaBuilder()->build(new EntityMetadataFactory()->parse(NotificationClaim::class));

        foreach (self::statements($generator, $table) as $sql) {
            $connection->execute($sql);
        }
    }

    public static function clock(): FakeClock
    {
        return new FakeClock(new DateTimeImmutable(self::START));
    }

    /**
     * @param ?int $retentionDays How long claims are kept, null for forever
     * @throws ConfigurationException|ReflectionException
     */
    public static function store(
        ConnectionInterface $connection,
        FakeClock $clock,
        ?int $retentionDays = 30,
        string $timezone = 'UTC',
    ): DatabaseNotificationClaimStore {
        return new DatabaseNotificationClaimStore(
            $connection,
            $clock,
            DatabaseTimezoneConfig::fromName($timezone),
            new NotificationDatabaseConfig(new FakeConfigRepository([
                'notification-database.claim_retention_days' => $retentionDays,
            ])),
        );
    }

    /**
     * @return array<string>
     */
    private static function statements(
        SqlGeneratorInterface $generator,
        Table $table,
    ): array {
        return $generator->generateUp(new SchemaDiff(tablesToCreate: ['notification_claims' => $table]));
    }
}
