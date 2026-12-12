<?php

declare(strict_types=1);

namespace Marko\Search\Tests\Driver;

use LogicException;
use Marko\Core\Container\Container;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Search\Config\SearchConfig;
use Marko\Search\Contracts\SearchableInterface;
use Marko\Search\Driver\DatabaseSearchDriverFactory;
use Marko\Search\Value\SearchCriteria;
use Marko\Testing\Fake\FakeConfigRepository;

readonly class FactoryTestArticleSearchable implements SearchableInterface
{
    public function getSearchableFields(): array
    {
        return ['headline' => 1.0];
    }
}

readonly class FactoryTestUserSearchable implements SearchableInterface
{
    public function getSearchableFields(): array
    {
        return ['name' => 1.0, 'email' => 1.0];
    }
}

class FactoryTestConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $queries = [];

    public function connect(): void {}

    public function disconnect(): void {}

    public function isConnected(): bool
    {
        return true;
    }

    public function query(
        string $sql,
        array $bindings = [],
    ): array {
        $this->queries[] = $sql;

        return [['count' => 0]];
    }

    public function execute(
        string $sql,
        array $bindings = [],
    ): int {
        return 0;
    }

    public function prepare(
        string $sql,
    ): StatementInterface {
        throw new LogicException('Not used');
    }

    public function lastInsertId(): int
    {
        return 0;
    }

    public function driverName(): string
    {
        return 'sqlite';
    }

    public function supportsReturning(): bool
    {
        return false;
    }

    public function quoteIdentifier(
        string $identifier,
    ): string {
        return "\"$identifier\"";
    }
}

it('creates a driver for the given table and searchable', function (): void {
    $connection = new FactoryTestConnection();
    $factory = new DatabaseSearchDriverFactory(
        $connection,
        new SearchConfig(new FakeConfigRepository(['search.max_per_page' => 5, 'search.max_offset' => 100])),
        new Container(),
    );

    $factory->create('articles', new FactoryTestArticleSearchable())
        ->search('a', SearchCriteria::create('a')->withPerPage(50));
    $factory->create('users', new FactoryTestUserSearchable())
        ->search('b', SearchCriteria::create('b'));

    expect($connection->queries)->toHaveCount(4)
        ->and($connection->queries[1])
        ->toContain('FROM "articles"')
        ->toContain('"headline"')
        ->toContain('LIMIT 5 ')
        ->and($connection->queries[3])
        ->toContain('FROM "users"')
        ->toContain('"name", "email"')
        ->toContain('LIMIT 5 ');
});
