---
title: marko/database-pgsql
description: PostgreSQL driver for the Marko framework database layer — provides connection, query building, introspection, and schema migration support.
---

PostgreSQL driver for the Marko framework database layer. Implements `ConnectionInterface`, `QueryBuilderInterface`, `IntrospectorInterface`, and `SqlGeneratorInterface` from [`marko/database`](/docs/packages/database/) using PostgreSQL-native features --- JSONB, UUID, SERIAL types, PDO-compatible `?` parameter placeholders, and double-quoted identifiers.

## Installation

```bash
composer require marko/database-pgsql
```

This automatically installs `marko/database` (the interface package) as a dependency.

## Configuration

Create a configuration file at `config/database.php`:

```php title="config/database.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'driver' => 'pgsql',
    'host' => Env::string('DB_HOST', 'localhost'),
    'port' => Env::int('DB_PORT', 5432, Range::between(1, 65535)),
    'database' => Env::string('DB_DATABASE', 'marko'),
    'username' => Env::string('DB_USERNAME', 'postgres'),
    'password' => Env::string('DB_PASSWORD', ''),
];
```

### Environment Variables

Set these in your `.env` file:

```env
DB_HOST=localhost
DB_PORT=5432
DB_DATABASE=your_database
DB_USERNAME=postgres
DB_PASSWORD=your_password
```

### TLS

Set `sslmode` in `config/database.php`; it is passed to libpq unchanged. Use `verify-full` for any server reached over a network: it encrypts the connection and checks that the server certificate is valid for `host`.

```php title="config/database.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'driver' => 'pgsql',
    // ...
    'sslmode' => Env::string('DB_SSLMODE', 'verify-full'),
    'ssl_ca' => Env::nullableString('DB_SSL_CA'),     // CA that signed the server certificate (sslrootcert)
    'ssl_cert' => Env::nullableString('DB_SSL_CERT'), // optional client certificate (sslcert)
    'ssl_key' => Env::nullableString('DB_SSL_KEY'),   // optional client key (sslkey)
];
```

| `sslmode` | Encrypted | Server verified |
|---|---|---|
| unset / `prefer` | If the server offers TLS --- an attacker in between can strip it | No |
| `require` | Yes | No |
| `verify-ca` | Yes | CA only, not the host name |
| `verify-full` | Yes | CA and host name |

Without `ssl_ca`, `verify-ca` and `verify-full` read the CA from `~/.postgresql/root.crt`. `ssl_cert` and `ssl_key` must be set together.

## Usage

Once configured, the PostgreSQL driver is automatically used when you interact with the database. See [`marko/database`](/docs/packages/database/) for entity definition and repository usage.

```php title="app/web/src/Service/MyService.php"
<?php

declare(strict_types=1);

namespace App\Web\Service;

use Marko\Database\Connection\ConnectionInterface;

class MyService
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public function doSomething(): void
    {
        // Connection is automatically PostgreSQL
        $result = $this->connection->query('SELECT * FROM users');
    }
}
```

### Query Builder

The PostgreSQL query builder uses PDO-compatible `?` placeholders and double-quoted identifiers. It supports selects, inserts, updates, deletes, joins, ordering, limits, and raw queries:

```php title="app/blog/src/Repository/PostRepository.php"
<?php

declare(strict_types=1);

namespace App\Blog\Repository;

use Marko\Database\Query\QueryBuilderInterface;
use SortDirection;

class PostRepository
{
    public function __construct(
        private QueryBuilderInterface $queryBuilder,
    ) {}

    public function findPublished(): array
    {
        return $this->queryBuilder
            ->table('posts')
            ->select('id', 'title', 'published_at')
            ->where('status', '=', 'published')
            ->orderBy('published_at', SortDirection::Descending)
            ->limit(10)
            ->get();
    }
}
```

### Transactions

`PgSqlConnection` implements `TransactionInterface`, providing `beginTransaction()`, `commit()`, `rollback()`, and a `transaction()` wrapper that auto-commits on success and rolls back on exception:

```php
use Marko\Database\Connection\ConnectionInterface;

$connection->transaction(function () use ($connection): void {
    $connection->execute('INSERT INTO accounts (name) VALUES (?)', ['Acme']);
    $connection->execute('INSERT INTO ledger (account, amount) VALUES (?, ?)', ['Acme', 100]);
});
```

Transactions nest: a `beginTransaction()` (or `transaction()`) inside an open transaction issues `SAVEPOINT marko_sp_N`, and the matching `commit()` / `rollback()` issues `RELEASE SAVEPOINT` / `ROLLBACK TO SAVEPOINT`. Rolling back to a savepoint also clears PostgreSQL's "current transaction is aborted" state, so the outer transaction can carry on after a failed statement in a nested one. See [Nested Transactions](/docs/packages/database/#nested-transactions) and [After-Commit Callbacks](/docs/packages/database/#after-commit-callbacks).

When a statement fails inside a transaction and your code catches the exception and carries on, PostgreSQL aborts the transaction: every later statement fails and nothing can be stored. Rather than let `commit()` look like it worked, the commit throws `TransactionException` ("A statement failed inside this transaction, so the database aborted it and nothing was committed"), with the server's `25P02` error as its previous exception. The transaction counts as rolled back: entities saved in it are put back, `afterRollback()` callbacks run, and `afterCommit()` callbacks do not. A nested `transaction()` whose callback swallowed a failure throws the same exception when it ends, after rolling back its savepoint, so the outer transaction can go on. Starting a nested `transaction()` or `beginTransaction()` in an aborted transaction throws it too, because PostgreSQL refuses the `SAVEPOINT`. `transaction(attempts: n)` does not retry it.

To let one statement fail and keep the rest, run it in a nested `transaction()` (a savepoint) and catch the exception outside that call:

```php
$connection->transaction(function () use ($connection): void {
    $connection->execute('INSERT INTO accounts (name) VALUES (?)', ['Acme']);

    try {
        $connection->transaction(function () use ($connection): void {
            $connection->execute('INSERT INTO ledger (account, amount) VALUES (?, ?)', ['Acme', 100]);
        });
    } catch (\Throwable) {
        // Only the ledger insert is undone; the account is still saved.
    }
});
```

Pass `attempts` to retry the outermost transaction on a deadlock (`40P01`) or serialization failure (`40001`), for example under `SERIALIZABLE` isolation. Set the isolation level as the first statement of the callback, so every attempt gets it:

```php
$connection->transaction(function () use ($connection): void {
    $connection->execute('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    // ...
}, attempts: 3);
```

See [Concurrency Errors and Retries](/docs/packages/database/#concurrency-errors-and-retries).

If the server connection is lost (a restart, failover, or `idle_session_timeout`/`idle_in_transaction_session_timeout` disconnect), outside a transaction the connection reconnects and runs the statement once more; inside a transaction it throws `LostConnectionException` and nothing is retried, until you roll back. A statement prepared before the loss must be prepared again. See [Lost Connections](/docs/packages/database/#lost-connections).

Row locks compile to `FOR UPDATE` / `FOR SHARE`, with optional `SKIP LOCKED` / `NOWAIT`, appended after `LIMIT`/`OFFSET`. PostgreSQL rejects `FOR UPDATE` together with `DISTINCT`, `GROUP BY` or `HAVING`, and on the nullable side of an outer join.

`upsert()` compiles to `INSERT ... ON CONFLICT (...) DO UPDATE SET col = EXCLUDED.col`, or `DO NOTHING` when there is nothing to update. PostgreSQL requires a unique index or constraint on exactly the `$uniqueBy` columns, and rejects a batch that contains the same conflict key twice (`ON CONFLICT DO UPDATE command cannot affect row a second time`). A statement can bind at most 65,535 values, so split very large batches.

## Driver-Specific Notes

### PostgreSQL Version

This driver supports PostgreSQL 14+. Older versions may work but are not tested.

### Schema

Connections use the database role's default `search_path` (normally `public`). There is no `schema` configuration key; to work in a different schema, set the role's `search_path` in PostgreSQL (for example, `ALTER ROLE app SET search_path TO my_schema;`).

`db:diff`, `db:migrate` and `TruncateDatabase` follow the `search_path`, the way PostgreSQL resolves an unqualified table name:

- A table name is looked up in the first schema on the path that holds it. With several schemas on the path, tables from all of them are seen, each name once.
- `db:migrate` creates new tables in the first schema on the path that exists, and changes existing tables where they are.
- `db:migrate` keeps its `migrations` table in the first schema on the path that exists. It creates the table there when that schema has none, even when a later schema on the path has one.
- A schema on the path that does not exist is skipped. If none of them exists, no tables are found and `db:migrate` fails with PostgreSQL's error `no schema has been selected to create in`.
- A setting changed with `ALTER ROLE` or `ALTER DATABASE` applies to new connections only.

The `migrations` table in the first schema is what makes a schema per tenant work. With a `search_path` of `tenant_a, public`, each tenant's schema gets its own `migrations` table and its own tables, also when `public` was migrated before.

:::caution
Putting a new schema in front of the one an existing app uses makes the next `db:migrate` run every migration again in the new schema, data migrations included. Until then `db:status` still reads the old `migrations` table and shows every migration as applied, so it does not warn you.
:::

To move an existing app to a new schema, do this before the first `db:migrate` on the new path. Create the schema, then move every table of the app, `migrations` included, in one transaction. Then set the role's `search_path`:

```sql
CREATE SCHEMA app AUTHORIZATION app_user;

BEGIN;
ALTER TABLE public.migrations SET SCHEMA app;
ALTER TABLE public.posts SET SCHEMA app;
-- one line for every other table of the app
COMMIT;

ALTER ROLE app_user SET search_path TO app, public;
```

Rows, indexes, foreign keys and the sequences of auto-increment columns move with their tables. `db:migrate` then says `Nothing to migrate.`, and later migrations create their tables in the new schema.

The app cannot find the moved tables until its connections use the new path, so do this in a maintenance window.

### Session Time Zone

After `SET NAMES`, every connection runs `SET TIME ZONE`, so the session follows [`database.timezone`](/docs/packages/database/#the-database-session-time-zone) whatever the server's or the role's `TimeZone` is, and a reconnect is pinned again:

| `database.timezone` | Statement |
|---|---|
| `UTC` (default) | `SET TIME ZONE 'UTC'` |
| A region such as `America/New_York` | `SET TIME ZONE 'America/New_York'` |
| A fixed offset or abbreviation such as `+05:30` or `CEST` | `SET TIME ZONE INTERVAL '+05:30' HOUR TO MINUTE` |

A fixed offset is sent as an interval because PostgreSQL reads a bare `'+05:30'` as a POSIX zone and inverts its sign. `DEFAULT CURRENT_TIMESTAMP`, `NOW()` and `LOCALTIMESTAMP` on `TIMESTAMP` columns then give the time in `database.timezone`. PostgreSQL ships its own zone data, so any zone in `pg_timezone_names` works. One the server rejects fails `connect()` with a `ConnectionException` naming the zone.

Behind PgBouncer in transaction pooling mode, session settings (`SET NAMES` and `SET TIME ZONE` alike) don't stick to the server connection your next statement runs on. Use session pooling, or set the same zone on the role (`ALTER ROLE app SET timezone = 'UTC'`).

### Native Types

PostgreSQL has excellent support for advanced data types. Marko leverages these native types:

| PHP Type | PostgreSQL Type |
|---|---|
| `array` | JSONB |
| `DateTimeImmutable` | TIMESTAMP (without time zone), with or without a declared `type` |
| `BackedEnum` | INTEGER for an int-backed enum, VARCHAR for a string-backed one |

### JSONB Columns

PostgreSQL stores `#[Column(type: 'json')]` properties as `JSONB` natively --- the binary format with better indexing and query performance than plain `JSON`. Use `array` or `?array` as the property type:

```php
use Marko\Database\Attributes\Column;

#[Column(type: 'json')]
public array $metadata = [];

#[Column(type: 'json')]
public ?array $settings = null;
```

Values are serialized and deserialized automatically. The root value must be an array --- top-level JSON scalars are not supported. See [marko/database](/docs/packages/database/) for JSON query operators (`whereJsonContains`, arrow-path syntax, `@>` containment, GIN index setup).

### UUID Primary Keys

PostgreSQL has native UUID support. Use the `type` and `default` parameters on the primary key column, and `generated: true` to let the database generate the key:

```php
use Marko\Database\Attributes\Column;

#[Column(primaryKey: true, type: 'uuid', default: 'gen_random_uuid()', generated: true)]
public string $id;
```

This generates `"id" UUID DEFAULT gen_random_uuid() PRIMARY KEY` (`gen_random_uuid()` is built into PostgreSQL 13+). A call to a function with no arguments is read as an expression, not a string; see [Column Defaults](/docs/packages/database/#column-defaults) for the other forms. With `generated: true`, `Repository::save()` and `insertBatch()` leave an unset key out of the `INSERT` and read the generated UUID back with `INSERT ... RETURNING`, so `$article->id` holds it after saving. `PgSqlConnection::supportsReturning()` returns `true`. Without `generated: true`, the key must be set in PHP before saving; see [Database-generated keys](/docs/packages/database/#database-generated-keys).

`Repository::find()` and `findOrFail()` accept `int|string`, so UUID-keyed repositories work without any additional configuration:

```php
$article = $articleRepository->find('018e2b3c-d1a2-7000-a1b2-c3d4e5f60708');
```

### Migrations Run in a Transaction

Each migration runs in its own transaction, together with the write to the `migrations` table, so a failure rolls the whole migration back. Statements PostgreSQL refuses inside a transaction (`CREATE INDEX CONCURRENTLY`, `DROP INDEX CONCURRENTLY`, `VACUUM`, `ALTER TYPE ... ADD VALUE` used in the same migration) need `#[WithoutTransaction]` on the migration class. A migration that catches a failed statement and carries on fails too, because PostgreSQL aborts the transaction after any error. See [Migration Transactions](/docs/packages/database/#migration-transactions).

### Type Changes

Without a `USING` clause, `ALTER COLUMN ... TYPE` only makes conversions PostgreSQL considers safe, so `VARCHAR` to `INTEGER` fails with `column "quantity" cannot be cast automatically to type integer`. A generated type change always casts explicitly, in both the up and the down migration:

```sql
ALTER TABLE "items" ALTER COLUMN "quantity" DROP DEFAULT,
    ALTER COLUMN "quantity" TYPE INTEGER USING "quantity"::INTEGER,
    ALTER COLUMN "quantity" SET DEFAULT 0
```

- **The cast is explicit, not lenient.** A row that doesn't convert (`'abc'` to `INTEGER`) fails the migration inside its transaction, and nothing changes.
- **The default is dropped before the type changes and set again after it.** An old default that can't be cast (`'0'` on a `VARCHAR` becoming `INTEGER`) never blocks the change. An auto-increment column keeps its sequence default, so widening an `integer` key to `bigint` keeps generating ids from the same sequence.
- **Anything a cast can't express** (splitting a column, parsing a custom format) still needs a hand-written migration.

#### Auto-Increment Keys

A `SERIAL` sequence has its own type, and its `MAXVALUE` comes from that type. Widening only the column would leave the sequence stopping at 2,147,483,647. When an auto-increment key changes between `smallint`, `integer` and `bigint`, the generated migration changes the column and the sequence that feeds it in one statement:

```sql
DO $$
DECLARE
    sequence_name text := pg_get_serial_sequence('"posts"', 'id');
BEGIN
    IF sequence_name IS NULL THEN
        RAISE EXCEPTION USING MESSAGE = 'Column "id" of table "posts" is auto-increment, but no sequence is owned by it, ...';
    END IF;
    ALTER TABLE "posts" ALTER COLUMN "id" TYPE BIGINT USING "id"::BIGINT;
    EXECUTE format('ALTER SEQUENCE %s AS BIGINT', sequence_name);
END
$$
```

- **Widening raises `MAXVALUE` with the type**, so the insert after id 2,147,483,647 gets 2,147,483,648.
- **The down migration narrows both back.** When the sequence has already passed the smaller type's range, PostgreSQL refuses (`RESTART value (...) cannot be greater than MAXVALUE (...)`), and the column keeps its wider type.
- **The sequence must be owned by the column.** `SERIAL` and `BIGSERIAL` columns, including every key Marko creates, already are. A key that reads from a sequence it doesn't own fails before anything changes, with an error naming the table and column. Run `ALTER SEQUENCE ... OWNED BY "posts"."id"`, then run the migration again.
- **Names containing `$$` are safe.** The block is dollar-quoted with `$$` only when that cannot occur inside it. Otherwise it uses `$marko$` (or `$marko_1$`, `$marko_2$`, ...), so a table or column name can never end the block early.
- **Identity columns** (`GENERATED ... AS IDENTITY`) work the same way. PostgreSQL already changes their sequence with the column, so the sequence step changes nothing.

### Expression Defaults

PostgreSQL stores a deparsed form of an expression default, with its own casts and parentheses: `now() + interval '1 day'` comes back as `(now() + '1 day'::interval)`, and `'a' || 'b'` on a `text` column as `('a'::text || 'b'::text)`. Write the expression as you would in SQL:

```php
use Marko\Database\Attributes\Column;
use Marko\Database\Schema\Expression;

#[Column(type: 'timestamp', default: new Expression("now() + interval '1 day'"))]
public DateTimeImmutable $expiresAt;
```

When an `Expression` default differs from the stored one, `PgSqlIntrospector::matchesStoredDefault()` opens a transaction, creates `CREATE TEMP TABLE marko_default_probe` with one column of the real column's type (`format_type()`) and your expression as its default, reads back the default PostgreSQL stored, and rolls back. Inside an open transaction it uses a savepoint. If both defaults deparse to the same text, `db:diff` reports no change. If PostgreSQL rejects the expression or the probe table, the diff fails with an `ExpressionDefaultProbeException` naming the column, expression and database error; the post-migration drift check of `db:migrate` outside development only warns. The connection's user needs the `TEMPORARY` privilege on the database, which PostgreSQL grants to everyone by default. See [Column Defaults](/docs/packages/database/#column-defaults).

### Unique Constraints

An inline `UNIQUE` (a new table or column with `unique: true`) creates a unique constraint, `<table>_<column>_key`, which `DROP INDEX` cannot remove. The introspector marks the index behind it (`Index::$constraint`), so removing `unique: true` from the column generates:

```sql
ALTER TABLE "users" DROP CONSTRAINT "users_email_key"
```

and the down migration restores it with `ALTER TABLE "users" ADD CONSTRAINT "users_email_key" UNIQUE ("email")`. Adding `unique: true` to an existing column creates a unique index, `<table>_<column>_unique`, dropped with `DROP INDEX` in down. PostgreSQL silently truncates identifiers to 63 bytes, so Marko [shortens a derived name over 63 bytes with a hash](/docs/packages/database/#index-and-foreign-key-names) (the `_unique`, `_index` and `fk_` names) and rejects a `name:` over 63 bytes on `#[Index]` or `#[ForeignKey]`, rather than let the database hold a name the entity does not. See [Unique Columns on Existing Tables](/docs/packages/database/#unique-columns-on-existing-tables).

### Partial Indexes

`#[Index(..., where: '...')]` generates `CREATE INDEX ... WHERE <predicate>`, and the introspector reads the predicate back from `pg_indexes`, so a partial index round-trips without drift. See [Partial Indexes](/docs/packages/database/#partial-indexes).

### Foreign Keys and Renaming Indexes

Composite foreign keys declared with `#[ForeignKey]` are read back with their columns paired in order, so they settle with an empty `db:diff` ([Composite and Named Foreign Keys](/docs/packages/database/#composite-and-named-foreign-keys)). Index renames are a plain `DROP INDEX` followed by `CREATE INDEX`.

On PostgreSQL a foreign key depends on the unique index it references. Renaming such an index, including switching it to a derived name, fails at `DROP INDEX` because the foreign key still needs it. Keep an explicit `name:` on every unique index that another table's foreign key references. See [Renaming Indexes](/docs/packages/database/#renaming-indexes).

## Postgres-Wire-Compatible Databases (CockroachDB, YugabyteDB, etc.)

`PgSqlConnection` speaks pure PDO over the PostgreSQL wire protocol and contains no Postgres-specific dialect logic, so any database that is wire-compatible with PostgreSQL can reuse it without a custom driver. Point your `DB_HOST` at CockroachDB, YugabyteDB, or another compatible engine and the rest of the stack works as-is. See the [Wire-compatible database variants](/docs/packages/database/#wire-compatible-database-variants) section of the database guide for the full pattern and configuration example.

## API Reference

### PgSqlConnection

Implements `ConnectionInterface`, `TransactionInterface`, `PendingAfterCommitInterface`, `EntityRollbackInterface`, `TransactionalDdlInterface` and `ResettableInterface`. Connects lazily on first query. The driver module registers one shared instance per request (per worker under a long-running runtime), and `TransactionInterface` resolves to that same instance. See [Transactions](/docs/packages/database/#transactions).

| Method | Description |
|---|---|
| `connect(): void` | Establish the PDO connection (called automatically) |
| `disconnect(): void` | Close the connection and discard the transaction depth and pending callbacks |
| `isConnected(): bool` | Check if currently connected |
| `query(string $sql, array $bindings = []): array` | Execute a query and return rows as associative arrays |
| `execute(string $sql, array $bindings = []): int` | Execute a statement and return the affected row count |
| `prepare(string $sql): StatementInterface` | Prepare a statement for repeated execution |
| `lastInsertId(): int` | Get the last inserted ID |
| `supportsReturning(): bool` | Always `true`: `INSERT ... RETURNING` is available, so repositories read generated keys back |
| `supportsTransactionalDdl(): bool` | Always `true`: PostgreSQL rolls back schema changes, so each migration runs in one transaction. See [Migration Transactions](/docs/packages/database/#migration-transactions) |
| `quoteIdentifier(string $identifier): string` | Quote a table or column name with double quotes through `PgSqlIdentifier` (`group` becomes `"group"`, and `displayName` keeps its case); needs no live connection |
| `beginTransaction(): void` | Start a transaction, or a savepoint when one is open |
| `commit(): void` | Commit the innermost level (`RELEASE SAVEPOINT` when nested); throws `TransactionException` when none is open, or when a failed statement left the transaction aborted |
| `rollback(): void` | Roll back the innermost level (`ROLLBACK TO SAVEPOINT` when nested); throws `TransactionException` when none is open |
| `inTransaction(): bool` | Check if a transaction is active |
| `transactionLevel(): int` | Number of open levels (0 outside a transaction) |
| `transaction(callable $callback, int $attempts = 1, int\|Closure\|null $backoff = null): mixed` | Execute a callback inside an auto-managed transaction (a savepoint when nested); the outermost call runs up to `$attempts` times on a deadlock or serialization failure, waiting between attempts as `$backoff` says ([Backoff](/docs/packages/database/#backoff)) |
| `afterCommit(callable $callback): void` | Run the callback after the outermost commit (immediately outside a transaction) |
| `afterRollback(callable $callback): void` | Run the callback if its level rolls back |
| `runPendingAfterCommitCallbacks(): void` | Run the queued `afterCommit()` callbacks without committing (`PendingAfterCommitInterface`); for test helpers such as `RefreshDatabase`, not production code |
| `entityRollbackLog(): ?EntityRollbackLog` | The log of the entities saved in the innermost open level, or `null` outside a transaction (`EntityRollbackInterface`); the repository uses it to restore them on rollback. See [Entities After a Rollback](/docs/packages/database/#entities-after-a-rollback) |
| `reset(): void` | Roll back every level left open by a failed request and drop pending callbacks; never opens a connection, and does not throw when the server is gone |

### PgSqlStatement

Implements `StatementInterface`. Wraps a prepared PDO statement.

| Method | Description |
|---|---|
| `execute(array $bindings = []): bool` | Execute the prepared statement with bindings |
| `fetchAll(): array` | Fetch all rows as associative arrays |
| `fetch(): ?array` | Fetch the next row, or `null` if none |
| `rowCount(): int` | Get the number of affected rows |

### PgSqlExceptionTranslator

Turns a `PDOException` raised by `query()`, `execute()`, `prepare()` or `PgSqlStatement::execute()` into a typed exception from `marko/database`, keyed on the SQLSTATE: `23505` unique, `23503` foreign key, `23502` not null, `23514` check, `40P01` `DeadlockException`, `40001` `SerializationFailureException`, `55P03` `LockTimeoutException` (`NOWAIT` and `lock_timeout`), `LostConnectionException` for a lost connection (any `08xxx` class, `57P01`, `57P02`, `57P03`, `57P05`, `25P03`, or `HY000` with a libpq message such as "no connection to the server", "server closed the connection unexpectedly", "terminating connection due to", "SSL SYSCALL error", "could not receive data from server", "could not send data to server" or "connection to server"), anything else `QueryException` (`57014` query canceled included: the session is still alive). Failed `BEGIN`, `COMMIT`, `SAVEPOINT`, `RELEASE SAVEPOINT` and `ROLLBACK` statements are translated the same way, so a serialization failure detected at `COMMIT` is a `SerializationFailureException`. The constraint, table and column are parsed from the server message, and the `DETAIL:` line (which echoes row data) is never copied. `PgSqlConnection` and `PgSqlStatement` take it as an optional constructor argument (`exceptionTranslator`). See [Query and Constraint Exceptions](/docs/packages/database/#query-and-constraint-exceptions) and [Concurrency Errors and Retries](/docs/packages/database/#concurrency-errors-and-retries).

| Method | Description |
|---|---|
| `translate(PDOException $exception, string $sql, array $bindings): QueryException` | Map a driver error to the typed exception, keeping the `PDOException` as `getPrevious()` |

### PgSqlQueryBuilder

Implements `QueryBuilderInterface` by extending the abstract `Marko\Database\Query\SqlQueryBuilder` from `marko/database`. Fluent builder for PostgreSQL queries.

It converts dates and backed enums, see [Dates and enums in queries](/docs/packages/database/#dates-and-enums-in-queries). `PgSqlQueryBuilder` and `PgSqlQueryBuilderFactory` take an optional last constructor argument, `databaseTimezoneConfig`; dates are written in UTC when it is omitted. `PgSqlConnection` and `PgSqlStatement` throw a `ConnectionException` naming the parameter for an object that cannot be bound.

| Method | Description |
|---|---|
| `table(string $table, ?string $alias = null): static` | Set the target table, optionally aliased (`table AS alias`) |
| `select(string ...$columns): static` | Choose columns (defaults to `*`) |
| `selectRaw(string $expression, array $bindings = []): static` | Append a raw SQL expression to the SELECT list |
| `where(string $column, string $operator, mixed $value): static` | Add a WHERE condition |
| `orWhere(string $column, string $operator, mixed $value): static` | Add an OR WHERE condition |
| `whereIn(string $column, array $values): static` | Add a WHERE IN condition |
| `whereNotIn(string $column, array $values): static` | Add a WHERE NOT IN condition (an empty list matches every row) |
| `whereColumn(string $first, string $operator, string $second): static` | Compare two columns; both sides are identifiers, never bindings |
| `whereExists(callable\|QueryBuilderInterface $subquery): static` | Add a WHERE EXISTS subquery (a builder, or a callable that configures a fresh one) |
| `whereNotExists(callable\|QueryBuilderInterface $subquery): static` | Add a WHERE NOT EXISTS subquery |
| `whereNull(string $column): static` | Add a WHERE IS NULL condition |
| `whereNotNull(string $column): static` | Add a WHERE IS NOT NULL condition |
| `whereRaw(string $expression, array $bindings = []): static` | Add a raw SQL WHERE condition, AND-combined with other conditions |
| `join(string $table, string $first, string $operator, string $second): static` | INNER JOIN |
| `leftJoin(string $table, string $first, string $operator, string $second): static` | LEFT JOIN |
| `rightJoin(string $table, string $first, string $operator, string $second): static` | RIGHT JOIN |
| `orderBy(string $column, SortDirection $direction = SortDirection::Ascending): static` | Add ORDER BY clause |
| `orderByRaw(string $expression, SortDirection $direction = SortDirection::Ascending): static` | Order by a raw SQL expression |
| `limit(int $limit): static` | Set LIMIT |
| `offset(int $offset): static` | Set OFFSET |
| `get(): array` | Execute SELECT and return all rows |
| `first(): ?array` | Execute SELECT with LIMIT 1 and return the row or `null` |
| `insert(array $data, ?string $primaryKey = null): int` | Insert a row and return the generated primary key via `RETURNING`. Defaults to `id`; pass the column name when the table uses a non-`id` primary key. Throws `InsertReturningException` if the `RETURNING` clause does not produce the expected column. |
| `update(array $data): int` | Update matching rows and return affected count. A value may be a [`Sql::expr()`](/docs/packages/database/#updating-with-expressions) |
| `increment(string $column, int\|float $amount = 1): int` | Add to a column (a negative amount subtracts) and return the affected count |
| `updateReturning(array $data, array $columns): array` | Update matching rows and return the given columns (`UPDATE ... RETURNING`) |
| `delete(): int` | Delete matching rows and return affected count |
| `count(?string $column = null): int` | Return the count of matching rows (`COUNT(*)` or `COUNT(column)`) |
| `sum(string $column): int\|float\|null` | Return the sum of a column, or `null` when no row matches |
| `avg(string $column): int\|float\|null` | Return the average of a column, or `null` when no row matches |
| `min(string $column): int\|float\|string\|null` | Return the minimum value of a column, or `null` when no row matches |
| `max(string $column): int\|float\|string\|null` | Return the maximum value of a column, or `null` when no row matches |
| `distinct(): static` | Add DISTINCT to the SELECT clause |
| `groupBy(string ...$columns): static` | Add GROUP BY columns |
| `having(string $expression, array $bindings = []): static` | Add a HAVING condition, AND-combined with earlier calls |
| `union(QueryBuilderInterface $other): static` | Append a UNION (deduplicates rows) |
| `unionAll(QueryBuilderInterface $other): static` | Append a UNION ALL (keeps duplicates) |
| `whereJsonContains(string $path, mixed $value): static` | WHERE JSONB column @> value (containment) |
| `whereJsonExists(string $path): static` | WHERE JSON key/path exists |
| `whereJsonMissing(string $path): static` | WHERE JSON key/path does not exist |
| `raw(string $sql, array $bindings = []): array` | Execute a raw SQL query |
| `lockForUpdate(): static` | Append `FOR UPDATE` (requires an open transaction) |
| `sharedLock(): static` | Append `FOR SHARE` (requires an open transaction) |
| `skipLocked(): static` | Append `SKIP LOCKED` to the lock |
| `noWait(): static` | Append `NOWAIT` to the lock |
| `upsert(array $rows, array $uniqueBy, ?array $update = null): int` | `INSERT ... ON CONFLICT (...) DO UPDATE` / `DO NOTHING`; returns the affected-row count |

### PgSqlConnectionFactory

Implements `ConnectionFactoryInterface`. Creates `PgSqlConnection` instances from a `DatabaseConfig`. Used by `marko/database-readwrite` to build per-connection instances for the write primary and each read replica.

| Method | Description |
|---|---|
| `make(DatabaseConfig $config): ConnectionInterface` | Create and return a new `PgSqlConnection` for the given config |

The factory hands every connection it makes the container-bound `TransactionBackoff`, so the write primary and the replicas wait between `transaction()` retries the same way as the default connection.

### PgSqlDatabaseCreator

Implements `DatabaseCreatorInterface` (through `AbstractDatabaseCreator`), and is bound to it by the driver. For each worker of a `pest --parallel` run, `marko/testing` calls `createIfMissing(DatabaseConfig $config): bool`, which connects to the `postgres` database, looks for the database in `pg_database`, and runs `CREATE DATABASE` when it is missing. It runs in a testing environment only, and the database user needs the right to create databases. See [Parallel runs](/docs/packages/testing/#parallel-runs).

### PgSqlIntrospector

Implements `IntrospectorInterface` and `ExpressionDefaultMatcherInterface`. Reads schema metadata from `information_schema` and `pg_catalog`.

| Method | Description |
|---|---|
| `getTables(): array` | List all table names in the schemas on the connection's `search_path`, or in the one schema passed as the optional `$schema` constructor argument |
| `getTable(string $name): ?Table` | Get full table metadata (columns, indexes, foreign keys) |
| `tableExists(string $name): bool` | Check if a table exists |
| `getColumns(string $table): array` | Get column definitions for a table. A default that isn't a literal is returned as an `Expression`, and a string literal that reads like a function (`'now()'`) as a `Literal` |
| `getIndexes(string $table): array` | Get non-primary-key indexes for a table. An index behind a unique constraint has `constraint` set |
| `getForeignKeys(string $table): array` | Get foreign key constraints for a table |
| `getPrimaryKey(string $table): array` | Get primary key column names |
| `matchesStoredDefault(string $table, string $column, Expression $expression): bool` | Whether the column would store its current default if it were declared with `$expression`, checked on a temporary table that is rolled back. Throws `ExpressionDefaultProbeException` when PostgreSQL rejects the expression or the probe table |

### PgSqlIdentifier

`PgSqlIdentifier` is the driver's one identifier-quoting rule. `PgSqlConnection::quoteIdentifier()`, `PgSqlGenerator`, `PgSqlQueryBuilder` and `PgSqlIntrospector` all quote through it, so a name is quoted the same way in migrations, queries and repository SQL.

| Method | Description |
|---|---|
| `static quote(string $identifier): string` | Wrap a name in double quotes and double any double quote inside it. Each part of a `table.column` name is quoted separately: `"posts"."order"`. Quoted names keep their case |

### PgSqlGenerator

Implements `SqlGeneratorInterface`. Generates PostgreSQL DDL for schema migrations --- uses `SERIAL`/`BIGSERIAL` for auto-increment, identifiers quoted through `PgSqlIdentifier`, and PostgreSQL-specific types (JSONB, BYTEA, etc.).

| Method | Description |
|---|---|
| `generateUp(SchemaDiff $diff): array` | Generate forward-migration SQL statements |
| `generateDown(SchemaDiff $diff): array` | Generate rollback SQL statements |
| `generateCreateTable(Table $table): string` | Generate a CREATE TABLE statement. A single primary key column is declared inline; several get one table-level `PRIMARY KEY ("a", "b")`. Throws `MigrationException` naming the column for a default it cannot write as SQL |
| `generateDropTable(string $tableName): string` | Generate a DROP TABLE statement |
| `generateAddColumn(string $table, Column $column): string` | Generate an ALTER TABLE ADD COLUMN statement. A primary key column gets its `ADD PRIMARY KEY` in the same statement |
| `generateDropColumn(string $table, string $columnName): string` | Generate an ALTER TABLE DROP COLUMN statement |
| `generateModifyColumn(string $table, Column $column, Column $oldColumn): string` | Generate one ALTER TABLE with the type (cast with `USING`), nullability and default changes from `$oldColumn` to `$column`. Throws `MigrationException` when none of those differ, or when the primary key or auto-increment changes |
| `generateAddIndex(string $table, Index $index): string` | Generate a CREATE INDEX statement, or `ADD CONSTRAINT ... UNIQUE` for an index that backs a unique constraint |
| `generateDropIndex(string $table, string $indexName): string` | Generate a DROP INDEX statement |
| `generateAddForeignKey(string $table, ForeignKey $foreignKey): string` | Generate an ADD CONSTRAINT FOREIGN KEY statement |
| `generateDropForeignKey(string $table, string $keyName): string` | Generate a DROP CONSTRAINT statement |

### InsertReturningException

Thrown by `PgSqlQueryBuilder::insert()` when the `RETURNING` clause does not return the expected primary key column. This happens when the `$primaryKey` argument does not match an actual column in the table, or when the column is absent from the result set. The exception message includes the table name and the column that was expected.

### ConnectionException

Thrown when a PostgreSQL connection fails. Includes the host, port, and database name in the message, with a suggestion to verify server status and credentials.
