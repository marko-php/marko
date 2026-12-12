<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Query;

use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Query\QueryBuilderInterface;
use Marko\Database\Sqlite\Connection\SqliteConnection;
use Marko\Database\Sqlite\Query\SqliteQueryBuilder;

function sqliteRawConditionsConnection(): SqliteConnection
{
    $connection = new SqliteConnection(DatabaseConfig::fromArray(['driver' => 'sqlite', 'database' => ':memory:']));
    $connection->execute(
        'CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, tenant_id INTEGER NOT NULL, title TEXT NOT NULL)',
    );
    $connection->execute(
        "INSERT INTO posts (id, user_id, tenant_id, title) VALUES (1, 1, 1, 'one'), (2, 1, 1, 'two'), (3, 2, 2, 'other tenant')",
    );

    return $connection;
}

/**
 * @param array<array<string, mixed>> $rows
 * @return array<int>
 */
function sqliteRawConditionsIds(
    array $rows,
): array {
    return array_map(intval(?), array_column($rows, 'id'));
}

describe('SqliteQueryBuilder raw where conditions', function (): void {
    it('keeps a whereRaw expression containing OR inside the other where conditions', function (): void {
        $rows = new SqliteQueryBuilder(sqliteRawConditionsConnection())
            ->table('posts')
            ->where('tenant_id', '=', 1)
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant'])
            ->get();

        expect(sqliteRawConditionsIds($rows))->toBe([1]);
    });

    it('keeps two whereRaw expressions apart when the first contains OR', function (): void {
        $rows = new SqliteQueryBuilder(sqliteRawConditionsConnection())
            ->table('posts')
            ->whereRaw('title = ? OR title = ?', ['other tenant', 'one'])
            ->whereRaw('tenant_id = ?', [1])
            ->get();

        expect(sqliteRawConditionsIds($rows))->toBe([1]);
    });

    it('keeps two whereRaw expressions apart when the second contains OR', function (): void {
        $rows = new SqliteQueryBuilder(sqliteRawConditionsConnection())
            ->table('posts')
            ->whereRaw('tenant_id = ?', [1])
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant'])
            ->get();

        expect(sqliteRawConditionsIds($rows))->toBe([1]);
    });

    it('leaves a whereRaw expression that is the only condition as written', function (): void {
        $connection = new SqliteRecordingConnection();

        new SqliteQueryBuilder($connection)
            ->table('posts')
            ->whereRaw('title = ? OR title = ?', ['one', 'two'])
            ->get();

        expect($connection->lastQuerySql)->toBe('SELECT * FROM "posts" WHERE title = ? OR title = ?');
    });

    it('groups a whereRaw expression containing OR in update and delete', function (): void {
        $scoped = fn (SqliteConnection $connection): QueryBuilderInterface => new SqliteQueryBuilder($connection)
            ->table('posts')
            ->where('tenant_id', '=', 1)
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant']);

        $updated = sqliteRawConditionsConnection();
        $scoped($updated)->update(['title' => 'changed']);
        $deleted = sqliteRawConditionsConnection();
        $scoped($deleted)->delete();

        expect($updated->query('SELECT id FROM posts WHERE title = ?', ['changed']))
            ->toBe([['id' => 1]])
            ->and(sqliteRawConditionsIds($deleted->query('SELECT id FROM posts ORDER BY id')))->toBe([2, 3]);
    });

    it('groups a whereRaw expression containing OR in an aggregate', function (): void {
        $count = new SqliteQueryBuilder(sqliteRawConditionsConnection())
            ->table('posts')
            ->where('tenant_id', '=', 1)
            ->whereRaw('title = ? OR title = ?', ['one', 'other tenant'])
            ->count();

        expect($count)->toBe(1);
    });

    it('keeps a whereRaw OR inside a whereExists subquery from escaping the correlation', function (): void {
        $rows = new SqliteQueryBuilder(sqliteRawConditionsConnection())
            ->table('posts')
            ->whereExists(
                fn (QueryBuilderInterface $query) => $query
                    ->table('posts', 'p')
                    ->whereColumn('p.user_id', '=', 'posts.user_id')
                    ->whereRaw('p.title = ? OR p.title = ?', ['one', 'one']),
            )
            ->orderBy('id')
            ->get();

        expect(sqliteRawConditionsIds($rows))->toBe([1, 2]);
    });

    it('combines two having calls with AND and keeps their bindings in order', function (): void {
        $rows = new SqliteQueryBuilder(sqliteRawConditionsConnection())
            ->table('posts')
            ->select('tenant_id')
            ->groupBy('tenant_id')
            ->having('COUNT(*) > ?', [1])
            ->having('tenant_id > ?', [0])
            ->get();

        expect($rows)->toBe([['tenant_id' => 1]]);
    });

    it('leaves a single having expression as written', function (): void {
        $connection = new SqliteRecordingConnection();

        new SqliteQueryBuilder($connection)
            ->table('posts')
            ->select('tenant_id')
            ->groupBy('tenant_id')
            ->having('COUNT(*) > ? OR MAX(id) > ?', [1, 5])
            ->get();

        expect($connection->lastQuerySql)->toBe(
            'SELECT "tenant_id" FROM "posts" GROUP BY "tenant_id" HAVING COUNT(*) > ? OR MAX(id) > ?',
        );
    });
});
