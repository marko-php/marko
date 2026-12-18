<?php

declare(strict_types=1);

namespace Marko\Database\Query;

use Marko\Core\Exceptions\UnsupportedFeatureException;
use Marko\Database\Exceptions\InvalidAggregateException;
use Marko\Database\Exceptions\InvalidBindingException;
use Marko\Database\Exceptions\InvalidColumnException;
use Marko\Database\Exceptions\InvalidJsonPathException;
use Marko\Database\Exceptions\LockException;
use Marko\Database\Exceptions\UnionShapeMismatchException;
use Marko\Database\Exceptions\UpsertException;
use SortDirection;

/**
 * Interface for building SQL queries with a fluent API.
 *
 * A DateTimeInterface value or binding is written in `database.timezone` and a BackedEnum as its backing
 * value, in every implementation. A pure enum is refused with an InvalidBindingException.
 */
interface QueryBuilderInterface
{
    /**
     * Set the target table for the query, optionally under an alias.
     *
     * With an alias the table compiles as `table AS alias` in SELECT, aggregate,
     * UPDATE and DELETE queries, and columns are qualified with the alias
     * (`alias.column`). An alias is required when a correlated subquery reads
     * the same table as its outer query. On MySQL, DELETE with an alias needs
     * MySQL 8.0.16 or later.
     *
     * @param string $table The table name
     * @param string|null $alias A plain identifier to alias the table as
     * @return static For fluent chaining
     * @throws InvalidColumnException When the table name or alias is not a valid identifier
     */
    public function table(
        string $table,
        ?string $alias = null,
    ): static;

    /**
     * Set the columns to select.
     *
     * @param string ...$columns Column names to select
     * @return static For fluent chaining
     */
    public function select(string ...$columns): static;

    /**
     * Add a raw SQL expression to the SELECT list.
     *
     * The expression is appended after any columns added via select(). Include
     * "AS alias" in the expression if you need a column alias. If no select()
     * call precedes this, the default '*' column is preserved (emitting
     * `SELECT *, <expression>`).
     *
     * Security: $expression must not contain semicolons, SQL comment markers,
     * or backticks. Never interpolate user-supplied values directly — use ?
     * placeholders and pass values via $bindings.
     *
     * Binding order: bindings from selectRaw() are positioned before any WHERE
     * bindings in the compiled query, in the order selectRaw() calls were made.
     *
     * Note: aggregate methods (count, min, max, sum, avg) build their own
     * SELECT list and ignore selectRaw additions.
     *
     * @param string $expression Raw SQL select expression (e.g. "COALESCE(a, b) AS resolved")
     * @param array<mixed>  $bindings   Positional bindings for ? placeholders in the expression
     * @return static For fluent chaining
     * @throws InvalidBindingException|InvalidColumnException When the expression contains dangerous patterns
     */
    public function selectRaw(
        string $expression,
        array $bindings = [],
    ): static;

    /**
     * Enable DISTINCT selection to deduplicate result rows.
     *
     * Note: When combined with union(), DISTINCT is applied only to this side
     * of the union (the left query). UNION already deduplicates its combined
     * result, so distinct() before union() is redundant but harmless.
     * distinct() before unionAll() is meaningful: it deduplicates this side
     * before concatenating the other side raw.
     *
     * @return static For fluent chaining
     */
    public function distinct(): static;

    /**
     * Add a WHERE condition.
     *
     * @param string $column The column name
     * @param string $operator The comparison operator
     * @param mixed $value The value to compare against
     * @return static For fluent chaining
     * @throws InvalidBindingException|InvalidColumnException
     */
    public function where(
        string $column,
        string $operator,
        mixed $value,
    ): static;

    /**
     * Add a WHERE IN condition.
     *
     * @param string $column The column name
     * @param array<mixed> $values The values to match against
     * @return static For fluent chaining
     * @throws InvalidBindingException|InvalidColumnException
     */
    public function whereIn(
        string $column,
        array $values,
    ): static;

    /**
     * Add a WHERE NOT IN condition.
     *
     * An empty $values list matches every row (nothing is excluded).
     *
     * @param string $column The column name
     * @param array<mixed> $values The values to exclude
     * @return static For fluent chaining
     * @throws InvalidBindingException|InvalidColumnException When the column name is invalid
     */
    public function whereNotIn(
        string $column,
        array $values,
    ): static;

    /**
     * Add a WHERE condition comparing two columns (e.g. "posts.author_id = users.id").
     *
     * Both sides are validated identifiers (plain or qualified), never bindings.
     * The operator must be one of =, !=, <>, <, >, <=, >=.
     *
     * @param string $first The left-hand column
     * @param string $operator The comparison operator
     * @param string $second The right-hand column
     * @return static For fluent chaining
     * @throws InvalidColumnException When a column or the operator is invalid
     */
    public function whereColumn(
        string $first,
        string $operator,
        string $second,
    ): static;

    /**
     * Add a WHERE EXISTS (subquery) condition.
     *
     * Pass a builder, or a callable that receives a fresh builder on the same
     * connection (from QueryBuilderFactoryInterface) and configures it in
     * place; the callable's return value is ignored. The subquery is compiled
     * when this query runs, through compileSubquery().
     *
     * Position: EXISTS / NOT EXISTS conditions compile after the other regular
     * where conditions (where, whereIn, whereNotIn, whereNull, whereNotNull,
     * whereColumn, the JSON wheres) and before whereRaw() conditions. The
     * subquery's bindings are placed at that same position.
     *
     * @param callable(QueryBuilderInterface): mixed|QueryBuilderInterface $subquery
     * @return static For fluent chaining
     */
    public function whereExists(
        callable|QueryBuilderInterface $subquery,
    ): static;

    /**
     * Add a WHERE NOT EXISTS (subquery) condition.
     *
     * Same arguments, compile position and binding order as whereExists().
     *
     * @param callable(QueryBuilderInterface): mixed|QueryBuilderInterface $subquery
     * @return static For fluent chaining
     */
    public function whereNotExists(
        callable|QueryBuilderInterface $subquery,
    ): static;

    /**
     * Add a WHERE IS NULL condition.
     *
     * @param string $column The column name
     * @return static For fluent chaining
     * @throws InvalidColumnException
     */
    public function whereNull(string $column): static;

    /**
     * Add a WHERE IS NOT NULL condition.
     *
     * @param string $column The column name
     * @return static For fluent chaining
     * @throws InvalidColumnException
     */
    public function whereNotNull(string $column): static;

    /**
     * Add a WHERE JSON_CONTAINS condition (checks if a JSON column/path contains a value).
     *
     * @param string $path   Column name or JSON path expression (e.g. "tags" or "data->roles")
     * @param mixed  $value  The value to search for (will be JSON-encoded as a binding)
     * @return static For fluent chaining
     * @throws InvalidJsonPathException|UnsupportedFeatureException When the path expression is invalid, or the driver cannot search for this value (SQLite: an object or nested array)
     */
    public function whereJsonContains(
        string $path,
        mixed $value,
    ): static;

    /**
     * Add a WHERE condition that checks a JSON path exists in a column.
     *
     * @param string $path JSON path expression (e.g. "data->middle_name")
     * @return static For fluent chaining
     * @throws InvalidJsonPathException When the path expression is invalid
     */
    public function whereJsonExists(
        string $path,
    ): static;

    /**
     * Add a WHERE condition that checks a JSON path does NOT exist in a column.
     *
     * @param string $path JSON path expression (e.g. "data->middle_name")
     * @return static For fluent chaining
     * @throws InvalidJsonPathException When the path expression is invalid
     */
    public function whereJsonMissing(
        string $path,
    ): static;

    /**
     * Add an OR WHERE condition.
     *
     * @param string $column The column name
     * @param string $operator The comparison operator
     * @param mixed $value The value to compare against
     * @return static For fluent chaining
     * @throws InvalidBindingException|InvalidColumnException
     */
    public function orWhere(
        string $column,
        string $operator,
        mixed $value,
    ): static;

    /**
     * Add a raw SQL WHERE condition with optional positional bindings.
     *
     * The expression is AND-combined with any other where conditions, in call
     * order, after the regular where()/whereIn/whereNull/etc. conditions and
     * after whereExists()/whereNotExists() conditions. Each expression is grouped
     * in parentheses when the query has other conditions, so an OR inside it does
     * not affect them.
     *
     * Aggregate methods (count, min, max, sum, avg) honor whereRaw conditions
     * the same way they honor where().
     *
     * Security: $expression must not contain semicolons, SQL comment markers,
     * or backticks. Never interpolate user-supplied values directly — use ?
     * placeholders and pass values via $bindings.
     *
     * Binding order: bindings from whereRaw() are positioned after any
     * selectRaw() bindings and after every other where binding (including
     * whereExists() subquery bindings), in the order whereRaw() calls were made.
     *
     * @param string $expression Raw SQL WHERE expression (e.g. "COALESCE(price, base) > ?")
     * @param array<mixed>  $bindings   Positional bindings for ? placeholders
     * @return static For fluent chaining
     * @throws InvalidBindingException|InvalidColumnException When the expression contains dangerous patterns
     */
    public function whereRaw(
        string $expression,
        array $bindings = [],
    ): static;

    /**
     * Add an INNER JOIN clause.
     *
     * @param string $table The table to join
     * @param string $first The first column
     * @param string $operator The comparison operator
     * @param string $second The second column
     * @return static For fluent chaining
     * @throws InvalidColumnException
     */
    public function join(
        string $table,
        string $first,
        string $operator,
        string $second,
    ): static;

    /**
     * Add a LEFT JOIN clause.
     *
     * @param string $table The table to join
     * @param string $first The first column
     * @param string $operator The comparison operator
     * @param string $second The second column
     * @return static For fluent chaining
     * @throws InvalidColumnException
     */
    public function leftJoin(
        string $table,
        string $first,
        string $operator,
        string $second,
    ): static;

    /**
     * Add a RIGHT JOIN clause.
     *
     * @param string $table The table to join
     * @param string $first The first column
     * @param string $operator The comparison operator
     * @param string $second The second column
     * @return static For fluent chaining
     * @throws InvalidColumnException
     */
    public function rightJoin(
        string $table,
        string $first,
        string $operator,
        string $second,
    ): static;

    /**
     * Add a GROUP BY clause.
     *
     * Column names are validated against the identifier whitelist (same rules as SELECT).
     *
     * @param string ...$columns Column names to group by
     * @return static For fluent chaining
     * @throws InvalidColumnException When a column name is invalid
     */
    public function groupBy(string ...$columns): static;

    /**
     * Add a HAVING clause with a raw expression and positional bindings.
     *
     * The expression string must not contain semicolons or SQL comments (-- or /*).
     * Only use ? placeholders for user-supplied values; never interpolate user input
     * directly into the expression string.
     *
     * Repeated calls are combined with AND, each expression grouped in parentheses,
     * with the bindings in call order.
     *
     * @param string $expression The raw HAVING expression (e.g. "COUNT(*) > ?")
     * @param array<mixed> $bindings Positional bindings for ? placeholders
     * @return static For fluent chaining
     * @throws InvalidBindingException|InvalidColumnException When the expression contains dangerous patterns
     */
    public function having(
        string $expression,
        array $bindings = [],
    ): static;

    /**
     * Add an ORDER BY clause.
     *
     * @param string $column The column to order by
     * @param SortDirection $direction The sort direction
     * @return static For fluent chaining
     * @throws InvalidColumnException|InvalidJsonPathException
     */
    public function orderBy(
        string $column,
        SortDirection $direction = SortDirection::Ascending,
    ): static;

    /**
     * Add an ORDER BY clause with a raw SQL expression.
     *
     * Security: $expression must not contain semicolons, SQL comment markers,
     * or backticks. This method does not accept bindings — ORDER BY operates on
     * column references and expressions, not user-supplied values. If you need
     * a value here, compute it in PHP and use orderBy() with a regular column.
     *
     * @param string $expression The raw SQL expression to order by (e.g. a COALESCE expression)
     * @param SortDirection $direction The sort direction
     * @return static For fluent chaining
     * @throws InvalidColumnException When the expression contains dangerous patterns
     */
    public function orderByRaw(
        string $expression,
        SortDirection $direction = SortDirection::Ascending,
    ): static;

    /**
     * Set the maximum number of rows to return.
     *
     * @param int $limit The limit
     * @return static For fluent chaining
     */
    public function limit(int $limit): static;

    /**
     * Set the number of rows to skip.
     *
     * @param int $offset The offset
     * @return static For fluent chaining
     */
    public function offset(int $offset): static;

    /**
     * Combine this query with another using UNION (deduplicates rows).
     *
     * ORDER BY and LIMIT called after union() apply to the combined result.
     * Both sides must select the same number of columns; a UnionShapeMismatchException
     * is thrown at compile time otherwise.
     *
     * Calling distinct() before union() on this builder is redundant but harmless —
     * UNION already deduplicates the combined result. It still emits SELECT DISTINCT
     * on this side of the union, which SQL engines accept.
     *
     * @param QueryBuilderInterface $other The right-hand query
     * @return static For fluent chaining
     * @throws UnionShapeMismatchException When column counts differ
     */
    public function union(QueryBuilderInterface $other): static;

    /**
     * Combine this query with another using UNION ALL (preserves duplicates).
     *
     * ORDER BY and LIMIT called after unionAll() apply to the combined result.
     * Both sides must select the same number of columns; a UnionShapeMismatchException
     * is thrown at compile time otherwise.
     *
     * Calling distinct() before unionAll() on this builder deduplicates only this
     * side of the union before the raw concatenation of the other side.
     *
     * @param QueryBuilderInterface $other The right-hand query
     * @return static For fluent chaining
     * @throws UnionShapeMismatchException When column counts differ
     */
    public function unionAll(QueryBuilderInterface $other): static;

    /**
     * Get the column count for this query (used for UNION shape validation).
     *
     * @return int Number of columns selected
     */
    public function getColumnCount(): int;

    /**
     * Compile this query to SQL and populate bindings (used when building UNION subqueries).
     *
     * @param array<mixed> &$bindings Bindings array to append into
     * @return string The compiled SQL for this side of the union
     * @throws InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function compileSubquery(array &$bindings): string;

    /**
     * Execute the query and return all rows.
     *
     * @return array<array<string, mixed>> The result rows
     * @throws InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function get(): array;

    /**
     * Execute the query and return the first row or null.
     *
     * @return array<string, mixed>|null The first row or null
     * @throws InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function first(): ?array;

    /**
     * Insert a new row into the table.
     *
     * @param array<string, mixed> $data Column-value pairs to insert
     * @param string|null $primaryKey The name of the primary key column (defaults to 'id' when null)
     * @return int The generated primary key value
     * @throws InvalidBindingException|InvalidColumnException
     */
    public function insert(
        array $data,
        ?string $primaryKey = null,
    ): int;

    /**
     * Update rows in the table.
     *
     * A value is bound as a parameter, so a plain string is never run as SQL.
     * To set a column from an SQL expression, pass Sql::expr('attempts + 1')
     * or Sql::expr('COALESCE(started_at, ?)', [$now]) as the value; its
     * bindings go where the expression sits, before the WHERE bindings.
     *
     * Security: the expression of a Sql value is checked like whereRaw(): it
     * must not contain semicolons, SQL comment markers, or backticks. Never
     * interpolate user-supplied values into it; pass them as bindings.
     *
     * @param array<string, mixed> $data Column-value pairs to update; a value may be a Sql expression
     * @return int Number of affected rows
     * @throws InvalidBindingException|InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function update(array $data): int;

    /**
     * Update the matched rows and return them in the same statement (`UPDATE ... RETURNING`).
     *
     * Supported on PostgreSQL and SQLite. MySQL and MariaDB do not support it and throw
     * UnsupportedFeatureException; run a lockForUpdate() select and the update in one transaction there.
     *
     * @param array<string, mixed> $data Column-value pairs to update; a value may be a Sql expression
     * @param list<string> $columns The columns to return, or ['*'] for every column
     * @return array<int, array<string, mixed>> The updated rows, with the values the update wrote
     * @throws InvalidBindingException|InvalidColumnException|InvalidJsonPathException|LockException|UnsupportedFeatureException
     */
    public function updateReturning(
        array $data,
        array $columns,
    ): array;

    /**
     * Add to a column in the database (`col = col + ?`) of the matched rows.
     *
     * A negative amount decrements. A NULL column stays NULL, and updated_at
     * is not touched.
     *
     * @param int|float $amount The amount to add (negative to subtract)
     * @return int Number of affected rows
     * @throws InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function increment(
        string $column,
        int|float $amount = 1,
    ): int;

    /**
     * Delete rows from the table.
     *
     * @return int Number of affected rows
     * @throws InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function delete(): int;

    /**
     * Get the count of matching rows.
     *
     * When $column is null, counts all rows (COUNT(*)).
     * When $column is provided, counts only non-null values in that column (COUNT(column)).
     *
     * Joins and where conditions are included. orderBy() and select() are ignored. The query must not use
     * distinct(), groupBy(), having(), limit(), offset(), union() or unionAll(): the aggregate would ignore
     * them and return a wrong result, so it throws.
     *
     * @param string|null $column Optional column name; null counts all rows
     * @return int The count
     * @throws InvalidAggregateException|InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function count(?string $column = null): int;

    /**
     * Get the minimum value of a column.
     *
     * Joins and where conditions are included. orderBy() and select() are ignored. The query must not use
     * distinct(), groupBy(), having(), limit(), offset(), union() or unionAll(): the aggregate would ignore
     * them and return a wrong result, so it throws.
     *
     * A numeric value is returned as an int or float, even from a text column (the string '01234' becomes 1234).
     * Any other value, such as text or a date, is returned as the string the database sent.
     *
     * @param string $column The column name
     * @return int|float|string|null The minimum value, or null if the result set is empty
     * @throws InvalidAggregateException|InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function min(string $column): int|float|string|null;

    /**
     * Get the maximum value of a column.
     *
     * Joins and where conditions are included. orderBy() and select() are ignored. The query must not use
     * distinct(), groupBy(), having(), limit(), offset(), union() or unionAll(): the aggregate would ignore
     * them and return a wrong result, so it throws.
     *
     * A numeric value is returned as an int or float, even from a text column (the string '01234' becomes 1234).
     * Any other value, such as text or a date, is returned as the string the database sent.
     *
     * @param string $column The column name
     * @return int|float|string|null The maximum value, or null if the result set is empty
     * @throws InvalidAggregateException|InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function max(string $column): int|float|string|null;

    /**
     * Get the sum of a numeric column.
     *
     * Joins and where conditions are included. orderBy() and select() are ignored. The query must not use
     * distinct(), groupBy(), having(), limit(), offset(), union() or unionAll(): the aggregate would ignore
     * them and return a wrong result, so it throws.
     *
     * @param string $column The column name
     * @return int|float|null The sum, or null if the result set is empty
     * @throws InvalidAggregateException|InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function sum(string $column): int|float|null;

    /**
     * Get the average of a numeric column.
     *
     * Joins and where conditions are included. orderBy() and select() are ignored. The query must not use
     * distinct(), groupBy(), having(), limit(), offset(), union() or unionAll(): the aggregate would ignore
     * them and return a wrong result, so it throws.
     *
     * @param string $column The column name
     * @return int|float|null The average, or null if the result set is empty
     * @throws InvalidAggregateException|InvalidColumnException|InvalidJsonPathException|LockException
     */
    public function avg(string $column): int|float|null;

    /**
     * Execute a raw SQL query with optional bindings.
     *
     * @param string $sql The raw SQL query
     * @param array<mixed> $bindings Parameter bindings
     * @return array<array<string, mixed>> The result rows
     * @throws InvalidBindingException
     */
    public function raw(
        string $sql,
        array $bindings = [],
    ): array;

    /**
     * Lock the selected rows for update (SELECT ... FOR UPDATE).
     *
     * Other transactions cannot update, delete or lock the rows until this
     * transaction ends. get() and first() throw LockException when no
     * transaction is open, because the lock would be released immediately.
     * Locks cannot be combined with aggregates or unions.
     *
     * @return static For fluent chaining
     */
    public function lockForUpdate(): static;

    /**
     * Lock the selected rows against concurrent writes while still letting
     * other transactions read and share-lock them (FOR SHARE on PostgreSQL,
     * LOCK IN SHARE MODE on MySQL). Same transaction rule as lockForUpdate().
     *
     * @return static For fluent chaining
     */
    public function sharedLock(): static;

    /**
     * Skip rows another transaction has locked instead of waiting for them
     * (SKIP LOCKED). Requires lockForUpdate() or sharedLock().
     *
     * @return static For fluent chaining
     */
    public function skipLocked(): static;

    /**
     * Fail immediately with a database error instead of waiting when a row
     * is locked by another transaction (NOWAIT). Requires lockForUpdate() or
     * sharedLock().
     *
     * @return static For fluent chaining
     */
    public function noWait(): static;

    /**
     * Insert rows, updating the existing row instead when one conflicts on
     * the $uniqueBy columns, in a single statement.
     *
     * Every row must name the same columns. When $update is null, every
     * inserted column except the $uniqueBy columns is updated from the new
     * row; pass a list to update only those columns, or [] to leave existing
     * rows untouched.
     *
     * PostgreSQL resolves conflicts against the unique index on exactly the
     * $uniqueBy columns (ON CONFLICT). MySQL resolves them against any
     * unique index or primary key the row violates (ON DUPLICATE KEY UPDATE).
     *
     * @param array<int, array<string, mixed>> $rows Rows of column-value pairs
     * @param array<int, string> $uniqueBy Columns of the unique index identifying an existing row
     * @param array<int, string>|null $update Columns to update on conflict (null = all but $uniqueBy)
     * @return int Affected-row count as reported by the driver (MySQL counts an updated row as 2)
     * @throws InvalidBindingException|InvalidColumnException|UpsertException
     */
    public function upsert(
        array $rows,
        array $uniqueBy,
        ?array $update = null,
    ): int;
}
