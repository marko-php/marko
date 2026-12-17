<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Testing;

use Marko\Core\Environment\AppEnvironment;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\PgSql\Testing\PgSqlDatabaseCreator;
use Marko\Database\PgSql\Tests\Fixtures\Creator\RecordingConnection;
use Marko\Database\PgSql\Tests\Fixtures\Creator\RecordingConnectionFactory;

function pgSqlCreatorConfig(
    string $database = 'app_test',
): DatabaseConfig {
    return DatabaseConfig::fromArray([
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 5432,
        'database' => $database,
        'username' => 'marko',
        'password' => 'secret',
    ]);
}

describe('PgSqlDatabaseCreator', function (): void {
    it('creates a missing PostgreSQL database through the postgres database', function (): void {
        $factory = new RecordingConnectionFactory();
        $creator = new PgSqlDatabaseCreator(
            new AppEnvironment(['APP_ENV' => 'testing']),
            $factory,
        );

        $created = $creator->createIfMissing(pgSqlCreatorConfig());

        expect($created)->toBeTrue()
            ->and($factory->config?->database)->toBe('postgres')
            ->and($factory->connection->statements)->toHaveCount(2)
            ->and($factory->connection->statements[0]['sql'])->toBe('SELECT 1 FROM pg_database WHERE datname = ?')
            ->and($factory->connection->statements[0]['bindings'])->toBe(['app_test'])
            ->and($factory->connection->statements[1]['sql'])->toBe('CREATE DATABASE "app_test"')
            ->and($factory->connection->disconnected)->toBeTrue();
    });

    it('does not create a PostgreSQL database that exists', function (): void {
        $factory = new RecordingConnectionFactory(new RecordingConnection(rows: [['?column?' => 1]]));
        $creator = new PgSqlDatabaseCreator(
            new AppEnvironment(['APP_ENV' => 'testing']),
            $factory,
        );

        $created = $creator->createIfMissing(pgSqlCreatorConfig());

        expect($created)->toBeFalse()
            ->and($factory->connection->statements)->toHaveCount(1)
            ->and($factory->connection->statements[0]['kind'])->toBe('query')
            ->and($factory->connection->disconnected)->toBeTrue();
    });

    it('quotes a database name with a dot as one identifier', function (): void {
        $factory = new RecordingConnectionFactory();
        $creator = new PgSqlDatabaseCreator(
            new AppEnvironment(['APP_ENV' => 'testing']),
            $factory,
        );

        $creator->createIfMissing(pgSqlCreatorConfig('app.test'));

        expect($factory->connection->statements[0]['bindings'])->toBe(['app.test'])
            ->and($factory->connection->statements[1]['sql'])->toBe('CREATE DATABASE "app.test"');
    });
});
