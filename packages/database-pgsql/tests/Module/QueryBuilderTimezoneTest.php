<?php

declare(strict_types=1);

namespace Marko\Database\PgSql\Tests\Module;

use DateTimeImmutable;
use DateTimeZone;
use Marko\Database\Config\DatabaseTimezoneConfig;
use Marko\Database\PgSql\Tests\Fixtures\SharedConnection\SharedConnectionContainer;
use Marko\Database\Query\QueryBuilderFactoryInterface;

describe('PostgreSQL query builder timezone wiring', function (): void {
    it('uses the container\'s timezone config in the container-built factory', function (): void {
        $container = SharedConnectionContainer::build(SharedConnectionContainer::config());
        $container->instance(DatabaseTimezoneConfig::class, DatabaseTimezoneConfig::fromName('Asia/Tokyo'));
        $date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('UTC'));
        $bindings = [];

        $container->get(QueryBuilderFactoryInterface::class)
            ->create()
            ->table('posts')
            ->where('created_at', '>', $date)
            ->compileSubquery($bindings);

        expect($bindings)->toBe(['2026-03-01 21:00:00']);
    });
});
