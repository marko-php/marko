<?php

declare(strict_types=1);

namespace Marko\Database\SQLite\Tests\Integration\DataMigrationRollback;

use Closure;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;

/**
 * The schema migration that creates the table the data migrations fill.
 */
const SCHEMA_MIGRATION = <<<'PHP'
    <?php

    declare(strict_types=1);

    use Marko\Database\Connection\ConnectionInterface;
    use Marko\Database\Migration\Migration;

    return new class () extends Migration
    {
        public function up(
            ConnectionInterface $connection,
        ): void {
            $connection->execute('CREATE TABLE post_statuses (name TEXT NOT NULL)');
        }

        public function down(
            ConnectionInterface $connection,
        ): void {
            $connection->execute('DROP TABLE post_statuses');
        }
    };
    PHP;

/**
 * A data migration that inserts one row into post_statuses and deletes it again.
 */
function dataMigrationFile(
    string $status,
): string {
    return <<<PHP
        <?php

        declare(strict_types=1);

        use Marko\\Database\\Connection\\ConnectionInterface;
        use Marko\\Database\\Migration\\DataMigration;

        return new class () extends DataMigration
        {
            public function up(
                ConnectionInterface \$connection,
            ): void {
                \$this->insert(\$connection, 'post_statuses', ['name' => '$status']);
            }

            public function down(
                ConnectionInterface \$connection,
            ): void {
                \$connection->execute("DELETE FROM post_statuses WHERE name = '$status'");
            }
        };
        PHP;
}

/**
 * Build a project with the schema migration and the given files under app/blog.
 *
 * @param array<string, string> $files Path inside app/blog => file content
 */
function dataMigrationRollbackProject(
    array $files,
): string {
    $base = createIntegrationProject([
        'core',
        'clock',
        'config',
        'database',
        'database-sqlite',
    ]);

    makeIntegrationDirectory("$base/config");
    makeIntegrationDirectory("$base/database/migrations");
    makeIntegrationDirectory("$base/app/blog");

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );
    file_put_contents("$base/database/migrations/20260101000000_create_post_statuses.php", SCHEMA_MIGRATION);

    file_put_contents(
        "$base/app/blog/composer.json",
        json_encode([
            'name' => 'app/blog',
            'autoload' => ['psr-4' => ['DataMigrationRollback' . bin2hex(random_bytes(6)) . '\\' => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    foreach ($files as $path => $content) {
        makeIntegrationDirectory(dirname("$base/app/blog/$path"));
        file_put_contents("$base/app/blog/$path", $content);
    }

    return $base;
}

/**
 * Boot the project in the testing environment and hand the app to the callback, then shut it down.
 *
 * @template T
 * @param Closure(Application): T $callback
 * @return T
 */
function withDataMigrationApp(
    string $base,
    Closure $callback,
): mixed {
    return withIntegrationAppEnv('testing', function () use ($base, $callback): mixed {
        $app = Application::boot($base);

        try {
            return $callback($app);
        } finally {
            $app->shutdown();
        }
    });
}

/**
 * @return list<string>
 */
function statusNames(
    Application $app,
): array {
    $rows = $app->container->get(ConnectionInterface::class)->query('SELECT name FROM post_statuses');

    return array_column($rows, 'name');
}

/**
 * @return list<string>
 */
function recordedMigrations(
    Application $app,
): array {
    $rows = $app->container->get(ConnectionInterface::class)->query('SELECT name FROM migrations ORDER BY name');

    return array_column($rows, 'name');
}

function tableExists(
    Application $app,
    string $table,
): bool {
    $rows = $app->container->get(ConnectionInterface::class)
        ->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);

    return $rows !== [];
}

/**
 * @return array<string, int> Migration name => batch
 */
function recordedBatches(
    Application $app,
): array {
    $rows = $app->container->get(ConnectionInterface::class)->query('SELECT name, batch FROM migrations');

    return array_column($rows, 'batch', 'name');
}

describe('rebuilding with data migrations', function (): void {
    afterEach(function (): void {
        removeIntegrationProject($this->base);
    });

    it('restores the rows of data migrations with db:rebuild', function (): void {
        $this->base = dataMigrationRollbackProject([
            'Data/001_post_statuses.php' => dataMigrationFile('draft'),
        ]);

        withDataMigrationApp($this->base, function (Application $app): void {
            runIntegrationCommand($app, 'db:migrate');
            $rebuild = runIntegrationCommand($app, 'db:rebuild');
            $batches = recordedBatches($app);

            expect($rebuild['exitCode'])->toBe(0, $rebuild['output'])
                ->and(statusNames($app))->toBe(['draft'])
                ->and(array_keys($batches))->toEqualCanonicalizing([
                    '001_post_statuses',
                    '20260101000000_create_post_statuses',
                ])
                ->and($batches['20260101000000_create_post_statuses'])
                ->toBeLessThan($batches['001_post_statuses']);
        });
    });
});

describe('rolling back data migrations', function (): void {
    afterEach(function (): void {
        removeIntegrationProject($this->base);
    });

    it('rolls back a batch that has a data migration', function (): void {
        $this->base = dataMigrationRollbackProject([
            'Data/001_post_statuses.php' => dataMigrationFile('draft'),
        ]);

        withDataMigrationApp($this->base, function (Application $app): void {
            $migrate = runIntegrationCommand($app, 'db:migrate');
            $rollback = runIntegrationCommand($app, 'db:rollback');

            expect($migrate['exitCode'])->toBe(0, $migrate['output'])
                ->and($rollback['exitCode'])->toBe(0, $rollback['output'])
                ->and(tableExists($app, 'post_statuses'))->toBeTrue()
                ->and(statusNames($app))->toBeEmpty()
                ->and(recordedMigrations($app))->toBe(['20260101000000_create_post_statuses']);
        });
    });

    it(
        'runs down() of a data migration before the schema migration it depends on is rolled back',
        function (string $command, array $arguments): void {
            $this->base = dataMigrationRollbackProject([
                'Data/001_post_statuses.php' => dataMigrationFile('draft'),
            ]);

            withDataMigrationApp($this->base, function (Application $app) use ($command, $arguments): void {
                runIntegrationCommand($app, 'db:migrate');
                $result = runIntegrationCommand($app, $command, $arguments);
                $dataPosition = strpos($result['output'], '001_post_statuses');
                $schemaPosition = strpos($result['output'], '20260101000000_create_post_statuses');

                expect($result['exitCode'])->toBe(0, $result['output'])
                    ->and($dataPosition)->toBeInt()
                    ->and($schemaPosition)->toBeInt()
                    ->and($dataPosition)->toBeLessThan($schemaPosition);
            });
        },
    )->with([
        'db:reset' => ['db:reset', []],
        'db:rollback --step=2' => ['db:rollback', ['--step=2']],
    ]);

    it('names the places it searched when a migration file is gone', function (): void {
        $this->base = dataMigrationRollbackProject([
            'Data/001_post_statuses.php' => dataMigrationFile('draft'),
            'src/Data/002_more_statuses.php' => dataMigrationFile('published'),
        ]);

        withDataMigrationApp($this->base, function (Application $app): void {
            runIntegrationCommand($app, 'db:migrate');
            unlink("$this->base/app/blog/Data/001_post_statuses.php");
            $rollback = runIntegrationCommand($app, 'db:rollback');

            expect($rollback['exitCode'])->toBe(1, $rollback['output'])
                ->and($rollback['output'])->toContain("Migration file for '001_post_statuses' not found")
                ->toContain('/database/migrations')
                ->toContain('/vendor/*/*/Data')
                ->toContain('/vendor/*/*/src/Data')
                ->toContain('/modules/*/*/Data')
                ->toContain('/modules/*/*/src/Data')
                ->toContain('/app/*/Data')
                ->toContain('/app/*/src/Data')
                ->and(statusNames($app))->toBe(['draft', 'published'])
                ->and(recordedMigrations($app))->toBe([
                    '001_post_statuses',
                    '002_more_statuses',
                    '20260101000000_create_post_statuses',
                ]);
        });
    });

    it('migrates again after a rollback with a data migration', function (): void {
        $this->base = dataMigrationRollbackProject([
            'Data/001_post_statuses.php' => dataMigrationFile('draft'),
        ]);

        withDataMigrationApp($this->base, function (Application $app): void {
            runIntegrationCommand($app, 'db:migrate');
            $statusAfterMigrate = runIntegrationCommand($app, 'db:status');
            $rollback = runIntegrationCommand($app, 'db:rollback');
            $migrateAgain = runIntegrationCommand($app, 'db:migrate');
            $statusAfterMigrateAgain = runIntegrationCommand($app, 'db:status');

            expect($rollback['exitCode'])->toBe(0, $rollback['output'])
                ->and($migrateAgain['exitCode'])->toBe(0, $migrateAgain['output'])
                ->and(statusNames($app))->toBe(['draft'])
                ->and($statusAfterMigrateAgain['output'])->toBe($statusAfterMigrate['output']);
        });
    });

    it('rolls back a data migration from src/Data', function (): void {
        $this->base = dataMigrationRollbackProject([
            'src/Data/002_more_statuses.php' => dataMigrationFile('published'),
        ]);

        withDataMigrationApp($this->base, function (Application $app): void {
            runIntegrationCommand($app, 'db:migrate');
            $rollback = runIntegrationCommand($app, 'db:rollback');

            expect($rollback['exitCode'])->toBe(0, $rollback['output'])
                ->and(statusNames($app))->toBeEmpty()
                ->and(recordedMigrations($app))->toBe(['20260101000000_create_post_statuses']);
        });
    });

    it('resets an app that has data migrations', function (): void {
        $this->base = dataMigrationRollbackProject([
            'Data/001_post_statuses.php' => dataMigrationFile('draft'),
        ]);

        withDataMigrationApp($this->base, function (Application $app): void {
            runIntegrationCommand($app, 'db:migrate');
            $reset = runIntegrationCommand($app, 'db:reset');

            expect($reset['exitCode'])->toBe(0, $reset['output'])
                ->and(recordedMigrations($app))->toBeEmpty()
                ->and(tableExists($app, 'post_statuses'))->toBeFalse();
        });
    });
});
