<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Connection;

use DateTimeImmutable;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Connection\ConnectionFactoryInterface;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Exceptions\ConnectionException;
use Marko\Database\Sqlite\Tests\Fixtures\SqliteContainer;
use stdClass;
use Stringable;

function sqliteMemoryConnection(): SqliteConnection
{
    $connection = new SqliteConnection(DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $connection->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT, flag INTEGER, payload TEXT)');

    return $connection;
}

enum SqliteBackedStatus: string
{
    case Active = 'active';
}

enum SqlitePureStatus
{
    case Active;
}

/**
 * @return array<string, array{0: object, 1: string}>
 */
function sqliteUnbindableObjects(): array
{
    return [
        'date' => [new DateTimeImmutable('2026-12-17 10:00:00'), DateTimeImmutable::class],
        'backed enum' => [SqliteBackedStatus::Active, SqliteBackedStatus::class],
        'pure enum' => [SqlitePureStatus::Active, SqlitePureStatus::class],
        'plain object' => [new stdClass(), stdClass::class],
    ];
}

describe('SqliteConnection queries', function (): void {
    it('throws a ConnectionException naming the parameter for an object that cannot be bound', function (
        object $value,
        string $type,
    ): void {
        $connection = sqliteMemoryConnection();

        $positional = null;
        $named = null;

        try {
            $connection->execute('INSERT INTO items (name, payload) VALUES (?, ?)', ['a', $value]);
        } catch (ConnectionException $positional) {
        }

        try {
            $connection->query('SELECT * FROM items WHERE name = :when', ['when' => $value]);
        } catch (ConnectionException $named) {
        }

        expect($positional)->toBeInstanceOf(ConnectionException::class)
            ->and($positional->getMessage())->toContain("parameter '2'")->toContain($type)
            ->and($named)->toBeInstanceOf(ConnectionException::class)
            ->and($named->getMessage())->toContain("parameter 'when'")->toContain($type);
    })->with(sqliteUnbindableObjects());

    it('returns rows as associative arrays from query', function (): void {
        $connection = sqliteMemoryConnection();
        $connection->execute('INSERT INTO items (name, flag) VALUES (?, ?), (?, ?)', ['a', 1, 'b', 2]);

        $rows = $connection->query('SELECT name, flag FROM items WHERE flag >= :min ORDER BY id', ['min' => 1]);

        expect($connection)->toBeInstanceOf(ConnectionInterface::class)
            ->and($rows)->toBe([['name' => 'a', 'flag' => 1], ['name' => 'b', 'flag' => 2]]);
    });

    it('returns the affected row count from execute', function (): void {
        $connection = sqliteMemoryConnection();
        $connection->execute('INSERT INTO items (name) VALUES (?), (?), (?)', ['a', 'b', 'c']);

        expect($connection->execute('UPDATE items SET flag = 1 WHERE name != ?', ['a']))->toBe(2);
    });

    it('binds booleans as integers and arrays as json', function (): void {
        $connection = sqliteMemoryConnection();
        $connection->execute(
            'INSERT INTO items (name, flag, payload) VALUES (?, ?, ?)',
            [null, true, ['k' => 'é', 'n' => [1, 2]]],
        );

        $row = $connection->query('SELECT name, flag, typeof(flag) AS type, payload FROM items')[0];

        expect($row['name'])->toBeNull()
            ->and($row['flag'])->toBe(1)
            ->and($row['type'])->toBe('integer')
            ->and($row['payload'])->toBe('{"k":"é","n":[1,2]}')
            ->and(fn () => $connection->execute('INSERT INTO items (payload) VALUES (?)', [[NAN]]))
            ->toThrow(ConnectionException::class);
    });

    it('returns the last inserted rowid from lastInsertId', function (): void {
        $connection = sqliteMemoryConnection();
        $connection->execute('INSERT INTO items (name) VALUES (?)', ['a']);
        $connection->execute('INSERT INTO items (name) VALUES (?)', ['b']);

        expect($connection->lastInsertId())->toBe(2);
    });

    it('reports sqlite as the driver name and supports returning', function (): void {
        $connection = sqliteMemoryConnection();

        expect($connection->driverName())->toBe('sqlite')
            ->and($connection->supportsReturning())->toBeTrue()
            ->and($connection->quoteIdentifier('items.name'))->toBe('"items"."name"');
    });

    it('prepares a statement that executes and fetches rows', function (): void {
        $connection = sqliteMemoryConnection();
        $insert = $connection->prepare('INSERT INTO items (name) VALUES (?)');
        $insert->execute(['a']);
        $insert->execute(['b']);
        $select = $connection->prepare('SELECT name FROM items ORDER BY id');
        $select->execute();

        expect($insert->rowCount())->toBe(1)
            ->and($select->fetch())->toBe(['name' => 'a'])
            ->and($select->fetchAll())->toBe([['name' => 'b']])
            ->and($select->fetch())->toBeNull();
    });

    it('throws a ConnectionException for an unbindable object in a prepared statement', function (): void {
        $connection = sqliteMemoryConnection();
        $insert = $connection->prepare('INSERT INTO items (name, payload) VALUES (?, ?)');
        $select = $connection->prepare('SELECT * FROM items WHERE name = :when');

        $positional = null;
        $named = null;

        try {
            $insert->execute(['a', new stdClass()]);
        } catch (ConnectionException $positional) {
        }

        try {
            $select->execute(['when' => SqliteBackedStatus::Active]);
        } catch (ConnectionException $named) {
        }

        expect($positional)->toBeInstanceOf(ConnectionException::class)
            ->and($positional->getMessage())->toContain("parameter '2'")->toContain(stdClass::class)
            ->and($named)->toBeInstanceOf(ConnectionException::class)
            ->and($named->getMessage())->toContain("parameter 'when'")->toContain(SqliteBackedStatus::class);
    });

    it('names an anonymous class without its file path', function (): void {
        $connection = sqliteMemoryConnection();

        $message = null;

        try {
            $connection->execute('INSERT INTO items (name) VALUES (?)', [new class () {}]);
        } catch (ConnectionException $e) {
            $message = $e->getMessage();
        }

        expect($message)->toContain('class@anonymous')
            ->not->toContain('.php')
            ->not->toContain("\0");
    });

    it('binds a Stringable object as its string', function (): void {
        $connection = sqliteMemoryConnection();
        $label = new class () implements Stringable
        {
            public function __toString(): string
            {
                return 'label';
            }
        };
        $connection->execute('INSERT INTO items (name) VALUES (?)', [$label]);
        $connection->prepare('INSERT INTO items (name) VALUES (:name)')->execute(['name' => $label]);

        expect($connection->query('SELECT name FROM items'))->toBe([['name' => 'label'], ['name' => 'label']]);
    });

    it('binds a GMP number as its string', function (): void {
        $connection = sqliteMemoryConnection();
        $number = gmp_init('123456789012345678901234567890');
        $connection->execute('INSERT INTO items (name) VALUES (?)', [$number]);
        $connection->prepare('INSERT INTO items (name) VALUES (:name)')->execute(['name' => $number]);

        expect($connection->query('SELECT name FROM items'))
            ->toBe([['name' => '123456789012345678901234567890'], ['name' => '123456789012345678901234567890']]);
    })->skip(!extension_loaded('gmp'), 'ext-gmp is not installed');

    it('makes a SqliteConnection from the connection factory', function (): void {
        $factory = SqliteContainer::build(SqliteContainer::config())->get(ConnectionFactoryInterface::class);
        $connection = $factory->make(DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));

        expect($factory)->toBeInstanceOf(ConnectionFactoryInterface::class)
            ->and($connection)->toBeInstanceOf(SqliteConnection::class)
            ->and($connection->isConnected())->toBeFalse();
    });
});
