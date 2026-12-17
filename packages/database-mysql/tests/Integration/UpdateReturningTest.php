<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Integration;

use Marko\Core\Container\Container;
use Marko\Core\Exceptions\UnsupportedFeatureException;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Query\MySqlQueryBuilderFactory;
use Marko\Database\MySql\Tests\Fixtures\IntegrationDatabase;

/*
 * updateReturning() against a real MySQL or MariaDB server. Neither supports UPDATE ... RETURNING, so the call
 * must throw before any statement runs. Uses the MARKO_TEST_MYSQL_* variables and skips when they are unset (fails
 * with MARKO_INTEGRATION_REQUIRED set). Creates and drops the update_returning_jobs table. Part of the
 * integration-services group.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    $config = IntegrationDatabase::config();

    if ($config === null) {
        $this->markTestSkipped(IntegrationDatabase::SKIP_REASON);
    }

    $this->connection = new MySqlConnection($config);
    $this->connection->execute('DROP TABLE IF EXISTS update_returning_jobs');
    $this->connection->execute(
        'CREATE TABLE update_returning_jobs (id INT PRIMARY KEY, status VARCHAR(20) NOT NULL)',
    );
    $this->connection->execute("INSERT INTO update_returning_jobs (id, status) VALUES (1, 'queued'), (2, 'done')");
    $this->jobs = fn () => new MySqlQueryBuilderFactory($this->connection, new Container())
        ->create()
        ->table('update_returning_jobs');
});

afterEach(function (): void {
    if (isset($this->connection)) {
        $this->connection->execute('DROP TABLE IF EXISTS update_returning_jobs');
        $this->connection->disconnect();
    }
});

describe('MySQL updateReturning()', function (): void {
    it('throws an unsupported feature exception from updateReturning()', function (): void {
        $attempt = fn () => ($this->jobs)()
            ->where('status', '=', 'queued')
            ->updateReturning(['status' => 'running'], ['id', 'status']);

        expect($attempt)->toThrow(UnsupportedFeatureException::class, 'updateReturning()')
            ->and($this->connection->query('SELECT id, status FROM update_returning_jobs ORDER BY id'))->toBe(
                [['id' => 1, 'status' => 'queued'], ['id' => 2, 'status' => 'done']],
            );
    });
});
