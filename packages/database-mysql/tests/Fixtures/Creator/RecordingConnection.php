<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Fixtures\Creator;

use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use RuntimeException;

/**
 * A ConnectionInterface that records every statement with its bindings, in order, and answers every query
 * with the rows it was given.
 */
class RecordingConnection implements ConnectionInterface
{
    /** @var list<array{kind: string, sql: string, bindings: array<int|string, mixed>}> */
    public array $statements = [];

    public bool $disconnected = false;

    /**
     * @param list<array<string, mixed>> $rows Rows every query() returns
     */
    public function __construct(
        private readonly array $rows = [],
    ) {}

    public function connect(): void {}

    public function disconnect(): void
    {
        $this->disconnected = true;
    }

    public function isConnected(): bool
    {
        return true;
    }

    public function query(
        string $sql,
        array $bindings = [],
    ): array {
        $this->statements[] = ['kind' => 'query', 'sql' => $sql, 'bindings' => $bindings];

        return $this->rows;
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        $this->statements[] = ['kind' => 'execute', 'sql' => $sql, 'bindings' => $bindings];

        return 0;
    }

    public function prepare(
        string $sql,
    ): StatementInterface {
        throw new RuntimeException('RecordingConnection does not support prepare()');
    }

    public function lastInsertId(): int
    {
        return 0;
    }

    public function driverName(): string
    {
        return 'mysql';
    }

    public function supportsReturning(): bool
    {
        return false;
    }

    public function quoteIdentifier(
        string $identifier,
    ): string {
        return '`' . $identifier . '`';
    }
}
