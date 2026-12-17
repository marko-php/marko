<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Query;

use Marko\Core\Exceptions\UnsupportedFeatureException;
use Marko\Database\MySql\Query\MySqlQueryBuilder;

describe('MySqlQueryBuilder updateReturning()', function (): void {
    it('throws an unsupported feature exception on MySQL and sends nothing', function (): void {
        $connection = new RecordingTransactionalConnection();
        $builder = new MySqlQueryBuilder($connection)->table('jobs')->where('id', '=', 7);

        expect(fn () => $builder->updateReturning(['status' => 'running'], ['id']))
            ->toThrow(UnsupportedFeatureException::class, 'updateReturning()')
            ->and($connection->lastQuerySql)->toBe('')
            ->and($connection->lastExecuteSql)->toBe('');
    });
});
