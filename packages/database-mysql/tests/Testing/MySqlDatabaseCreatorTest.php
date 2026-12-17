<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Testing;

use Marko\Core\Environment\AppEnvironment;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\MySql\Testing\MySqlDatabaseCreator;
use Marko\Database\MySql\Tests\Fixtures\Creator\RecordingConnection;
use Marko\Database\MySql\Tests\Fixtures\Creator\RecordingConnectionFactory;

function mySqlCreatorConfig(
    string $database = 'app_test',
): DatabaseConfig {
    return DatabaseConfig::fromArray([
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => $database,
        'username' => 'marko',
        'password' => 'secret',
    ]);
}

describe('MySqlDatabaseCreator', function (): void {
    it('creates a missing MySQL database through information_schema', function (): void {
        $factory = new RecordingConnectionFactory();
        $creator = new MySqlDatabaseCreator(
            new AppEnvironment(['APP_ENV' => 'testing']),
            $factory,
        );

        $created = $creator->createIfMissing(mySqlCreatorConfig());

        expect($created)->toBeTrue()
            ->and($factory->config?->database)->toBe('information_schema')
            ->and($factory->connection->statements)->toHaveCount(2)
            ->and($factory->connection->statements[0]['sql'])
            ->toBe('SELECT 1 FROM information_schema.schemata WHERE schema_name = ?')
            ->and($factory->connection->statements[0]['bindings'])->toBe(['app_test'])
            ->and($factory->connection->statements[1]['sql'])
            ->toBe('CREATE DATABASE `app_test` CHARACTER SET utf8mb4')
            ->and($factory->connection->disconnected)->toBeTrue();
    });

    it('does not create a MySQL database that exists', function (): void {
        $factory = new RecordingConnectionFactory(new RecordingConnection(rows: [['1' => 1]]));
        $creator = new MySqlDatabaseCreator(
            new AppEnvironment(['APP_ENV' => 'testing']),
            $factory,
        );

        $created = $creator->createIfMissing(mySqlCreatorConfig());

        expect($created)->toBeFalse()
            ->and($factory->connection->statements)->toHaveCount(1)
            ->and($factory->connection->statements[0]['kind'])->toBe('query')
            ->and($factory->connection->disconnected)->toBeTrue();
    });

    it('quotes a database name with a dot as one identifier', function (): void {
        $factory = new RecordingConnectionFactory();
        $creator = new MySqlDatabaseCreator(
            new AppEnvironment(['APP_ENV' => 'testing']),
            $factory,
        );

        $creator->createIfMissing(mySqlCreatorConfig('app.test'));

        expect($factory->connection->statements[0]['bindings'])->toBe(['app.test'])
            ->and($factory->connection->statements[1]['sql'])
            ->toBe('CREATE DATABASE `app.test` CHARACTER SET utf8mb4');
    });
});
