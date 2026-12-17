<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Query;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Container\Container;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\PgSql\Query\PgSqlQueryBuilder;
use Marko\Database\PgSql\Query\PgSqlQueryBuilderFactory;
use Marko\Database\Query\QueryBuilderInterface;

describe('PgSqlQueryBuilder timezone', function (): void {
    it('hands the configured timezone to every builder the factory creates', function (): void {
        $connection = new MockConnection();
        $timezoneConfig = DatabaseTimezoneConfig::fromName('Asia/Tokyo');
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));
        $factory = new PgSqlQueryBuilderFactory($connection, new Container(), $timezoneConfig);
        $ownFactoryBuilder = new PgSqlQueryBuilder($connection, databaseTimezoneConfig: $timezoneConfig);
        $bindings = [];

        $factory->create()->table('posts')->where('created_at', '>', $date)->compileSubquery($bindings);
        $factory->create()->table('posts')
            ->whereExists(fn (QueryBuilderInterface $query) => $query->table('tags')->where('added_at', '>', $date))
            ->compileSubquery($bindings);
        $ownFactoryBuilder->table('posts')
            ->whereExists(fn (QueryBuilderInterface $query) => $query->table('tags')->where('added_at', '>', $date))
            ->compileSubquery($bindings);

        expect($bindings)->toBe(['2026-03-01 21:00:00', '2026-03-01 21:00:00', '2026-03-01 21:00:00']);
    });
});
