<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Command\Fixtures;

use Closure;
use Marko\Database\Schema\Expression;
use Marko\Database\Schema\Table;
use Marko\Database\Tests\Diff\Fixtures\CountingMatcherIntrospector;

/**
 * Records for each database read whether the connection was running onPrimary() at that moment.
 */
class PrimaryTrackingIntrospector extends CountingMatcherIntrospector
{
    /**
     * @var list<array{call: string, onPrimary: bool}>
     */
    public array $reads = [];

    /**
     * @param Closure(string, string, Expression): bool $matches
     * @param array<string, Table> $tables
     */
    public function __construct(
        private readonly PrimaryReadStubConnection $connection,
        Closure $matches,
        array $tables = [],
    ) {
        parent::__construct($matches, $tables);
    }

    public function getTables(): array
    {
        $this->record('getTables');

        return parent::getTables();
    }

    public function getTable(
        string $name,
    ): ?Table {
        $this->record('getTable');

        return parent::getTable($name);
    }

    public function matchesStoredDefault(
        string $table,
        string $column,
        Expression $expression,
    ): bool {
        $this->record('matchesStoredDefault');

        return parent::matchesStoredDefault($table, $column, $expression);
    }

    private function record(
        string $call,
    ): void {
        $this->reads[] = ['call' => $call, 'onPrimary' => $this->connection->onPrimary];
    }
}
