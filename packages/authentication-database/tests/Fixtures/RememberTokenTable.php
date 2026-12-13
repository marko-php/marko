<?php

declare(strict_types=1);

namespace Marko\Authentication\Database\Tests\Fixtures;

use DateTimeImmutable;
use Marko\Authentication\Database\Entity\RememberToken;
use Marko\Authentication\Database\Repository\RememberTokenRepository;
use Marko\Authentication\Token\RememberTokenRecord;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Diff\DiffCalculator;
use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Diff\SqlGeneratorInterface;
use Marko\Database\Entity\EntityHydrator;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\SchemaBuilder;
use Marko\Database\Exceptions\EntityException;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Database\Schema\Table;
use Psr\Clock\ClockInterface;

/**
 * Builds the remember_tokens table on a real database the way db:migrate does (from the RememberToken entity,
 * through the driver's generator), and a RememberTokenRepository on it.
 */
class RememberTokenTable
{
    public const string TABLE = 'remember_tokens';

    public static function drop(
        ConnectionInterface $connection,
    ): void {
        $connection->execute('DROP TABLE IF EXISTS ' . $connection->quoteIdentifier(self::TABLE));
    }

    /**
     * @throws EntityException
     */
    public static function create(
        ConnectionInterface $connection,
        SqlGeneratorInterface $generator,
    ): void {
        $diff = new SchemaDiff(tablesToCreate: [self::TABLE => self::entityTable()]);

        foreach ($generator->generateUp($diff) as $sql) {
            $connection->execute($sql);
        }
    }

    /**
     * @throws EntityException
     */
    public static function diff(
        IntrospectorInterface $introspector,
    ): SchemaDiff {
        $databaseTable = $introspector->getTable(self::TABLE);

        return new DiffCalculator()->calculate(
            [self::TABLE => self::entityTable()],
            $databaseTable !== null ? [self::TABLE => $databaseTable] : [],
        );
    }

    public static function repository(
        ConnectionInterface $connection,
        ClockInterface $clock,
    ): RememberTokenRepository {
        $metadataFactory = new EntityMetadataFactory();

        return new RememberTokenRepository(
            connection: $connection,
            metadataFactory: $metadataFactory,
            hydrator: new EntityHydrator($metadataFactory),
            clock: $clock,
        );
    }

    public static function record(
        string $selector,
        DateTimeImmutable $expiresAt,
        string $guard = 'admin',
        int|string $userId = 1,
    ): RememberTokenRecord {
        return new RememberTokenRecord(
            guard: $guard,
            userId: $userId,
            selector: $selector,
            validatorHash: hash('sha256', "validator-$selector"),
            expiresAt: $expiresAt,
            userAgent: 'Safari on iPhone',
        );
    }

    /**
     * @throws EntityException
     */
    public static function entityTable(): Table
    {
        return new SchemaBuilder()->build(new EntityMetadataFactory()->parse(RememberToken::class));
    }
}
