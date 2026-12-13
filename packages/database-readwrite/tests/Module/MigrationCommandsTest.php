<?php

declare(strict_types=1);

namespace Marko\Database\ReadWrite\Tests\Module;

use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Database\Command\DiffCommand;
use Marko\Database\Command\MigrateCommand;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Diff\DiffCalculator;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Database\MySql\Introspection\MySqlIntrospector;
use Marko\Database\ReadWrite\Connection\ReadWriteConnection;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\Table;
use PDO;
use ReflectionClass;

/**
 * A node of a server that nothing listens on, so a test notices a connection attempt.
 *
 * @return array<string, int|string>
 */
function migrationCommandsServerNode(
    string $driver,
    string $database,
): array {
    return [
        'driver' => $driver,
        'host' => '127.0.0.1',
        'port' => 1,
        'database' => $database,
        'username' => 'marko',
        'password' => 'marko',
    ];
}

/**
 * Build a project that links the real packages and write config/database.php for a readwrite connection
 * whose write node is primary_db and whose read node is replica_db.
 *
 * @param array<string, mixed> $topLevel Extra top-level keys of config/database.php
 * @return string The project path
 */
function migrationCommandsProject(
    string $driver,
    array $topLevel = [],
): string {
    $project = createIntegrationProject([
        'core',
        'cli',
        'clock',
        'config',
        'routing',
        'database',
        "database-$driver",
        'database-readwrite',
    ]);

    $config = [
        'driver' => 'readwrite',
        'connections' => [
            'write' => migrationCommandsServerNode($driver, 'primary_db'),
            'read' => [migrationCommandsServerNode($driver, 'replica_db')],
        ],
        ...$topLevel,
    ];

    makeIntegrationDirectory("$project/config");
    file_put_contents(
        "$project/config/database.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($config, true) . ";\n",
    );

    return $project;
}

/**
 * Build a SQLite project with a readwrite connection (storage/write.sqlite and storage/read.sqlite)
 * and a schema migration that creates the statuses table.
 *
 * @return string The project path
 */
function migrationCommandsStatusesProject(): string
{
    $project = createIntegrationProject([
        'core',
        'cli',
        'clock',
        'config',
        'routing',
        'database',
        'database-sqlite',
        'database-readwrite',
    ]);

    makeIntegrationDirectory("$project/config");
    makeIntegrationDirectory("$project/database/migrations");
    file_put_contents(
        "$project/config/database.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export([
            'driver' => 'readwrite',
            'connections' => [
                'write' => ['driver' => 'sqlite', 'database' => "$project/storage/write.sqlite"],
                'read' => [['driver' => 'sqlite', 'database' => "$project/storage/read.sqlite"]],
            ],
        ], true) . ";\n",
    );
    file_put_contents(
        "$project/database/migrations/20260101000000_create_statuses.php",
        <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Database\Connection\ConnectionInterface;
            use Marko\Database\Migration\Migration;

            return new class () extends Migration
            {
                public function up(
                    ConnectionInterface $connection,
                ): void {
                    $connection->execute('CREATE TABLE statuses (name TEXT NOT NULL)');
                }

                public function down(
                    ConnectionInterface $connection,
                ): void {
                    $connection->execute('DROP TABLE statuses');
                }
            };
            PHP,
    );

    return $project;
}

/**
 * Build a SQLite project with a readwrite connection (storage/write.sqlite and storage/read.sqlite)
 * and an app module with a Note entity for the notes table.
 *
 * @return string The project path
 */
function migrationCommandsNotesProject(): string
{
    $project = createIntegrationProject([
        'core',
        'cli',
        'clock',
        'config',
        'routing',
        'database',
        'database-sqlite',
        'database-readwrite',
    ]);
    $namespace = 'MigrationNotes' . bin2hex(random_bytes(6));

    makeIntegrationDirectory("$project/config");
    makeIntegrationDirectory("$project/app/shop/src/Entity");
    file_put_contents(
        "$project/config/database.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export([
            'driver' => 'readwrite',
            'connections' => [
                'write' => ['driver' => 'sqlite', 'database' => "$project/storage/write.sqlite"],
                'read' => [['driver' => 'sqlite', 'database' => "$project/storage/read.sqlite"]],
            ],
        ], true) . ";\n",
    );
    file_put_contents(
        "$project/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );
    file_put_contents(
        "$project/app/shop/src/Entity/Note.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace\\Entity;

            use Marko\\Database\\Attributes\\Column;
            use Marko\\Database\\Attributes\\Table;
            use Marko\\Database\\Entity\\Entity;

            #[Table('notes')]
            class Note extends Entity
            {
                #[Column(primaryKey: true, autoIncrement: true)]
                public ?int \$id = null;

                #[Column(length: 255)]
                public string \$title = '';
            }
            PHP,
    );

    return $project;
}

/**
 * Register the Input and Output that only exist while a command runs, so a command class can be resolved.
 */
function migrationCommandsRegisterIo(
    Application $app,
): void {
    $app->container->instance(Input::class, new Input(['marko', 'db:migrate']));
    $app->container->instance(Output::class, new Output());
}

describe('migration commands with the readwrite driver', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->project = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->project !== null) {
            removeIntegrationProject($this->project);
        }

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    });

    it(
        'resolves MigrateCommand and DiffCommand when the driver is readwrite',
        function (string $driver): void {
            $this->project = migrationCommandsProject($driver);
            $this->app = Application::boot($this->project);
            migrationCommandsRegisterIo($this->app);

            expect($this->app->container->get(ConnectionInterface::class))->toBeInstanceOf(ReadWriteConnection::class)
                ->and($this->app->container->get(MigrateCommand::class))->toBeInstanceOf(MigrateCommand::class)
                ->and($this->app->container->get(DiffCommand::class))->toBeInstanceOf(DiffCommand::class);
        },
    )->with(['pgsql', 'mysql']);

    it('gives the MySQL introspector the database name of the write node', function (): void {
        $this->project = migrationCommandsProject('mysql');
        $this->app = Application::boot($this->project);

        $introspector = $this->app->container->get(IntrospectorInterface::class);

        expect($introspector)->toBeInstanceOf(MySqlIntrospector::class)
            ->and(new ReflectionClass(MySqlIntrospector::class)->getProperty('database')->getValue($introspector))
            ->toBe('primary_db');
    });

    it('applies migrations.ignore_indexes when the driver is readwrite', function (): void {
        $this->project = migrationCommandsProject('pgsql', [
            'migrations' => ['ignore_indexes' => ['notes_manual_idx']],
        ]);
        $this->app = Application::boot($this->project);
        $entitySchema = [
            'notes' => new Table(
                name: 'notes',
                columns: [new Column(name: 'id', type: 'INT', primaryKey: true)],
            ),
        ];
        $databaseSchema = [
            'notes' => new Table(
                name: 'notes',
                columns: [new Column(name: 'id', type: 'INT', primaryKey: true)],
                indexes: [
                    new Index(name: 'notes_manual_idx', columns: ['id']),
                    new Index(name: 'notes_other_idx', columns: ['id']),
                ],
            ),
        ];

        $diff = $this->app->container->get(DiffCalculator::class)->calculate($entitySchema, $databaseSchema);

        expect(array_map(
            static fn (Index $index): string => $index->name,
            $diff->tablesToAlter['notes']->indexesToDrop,
        ))->toBe(['notes_other_idx']);
    });

    it('runs schema changes on the write connection', function (): void {
        $this->project = migrationCommandsNotesProject();
        $write = $this->project . '/storage/write.sqlite';
        $read = $this->project . '/storage/read.sqlite';

        $this->app = Application::boot($this->project);

        $hasTable = static function (string $file, string $table): bool {
            $pdo = new PDO('sqlite:' . $file);
            $statement = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
            $statement->execute([$table]);

            return (int) $statement->fetchColumn() === 1;
        };

        $steps = [
            ['db:migrate', ['--generate'], true],
            ['db:status', [], true],
            ['db:rollback', ['--force'], false],
            ['db:migrate', ['--no-generate'], true],
            ['db:reset', ['--force'], false],
            ['db:rebuild', ['--force'], true],
        ];

        foreach ($steps as [$command, $arguments, $tableExists]) {
            $result = withIntegrationAppEnv(
                'testing',
                fn (): array => runIntegrationCommand($this->app, $command, $arguments),
            );

            expect($result['exitCode'])->toBe(0, $command . ":\n" . $result['output'])
                ->and($hasTable($write, 'notes'))->toBe($tableExists, "$command: notes table in write.sqlite");
        }

        $pdo = new PDO('sqlite:' . $read);

        expect($pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")->fetchColumn())->toBe(0);
    });

    it('reads the schema for db:diff from the write connection', function (): void {
        $this->project = migrationCommandsNotesProject();
        $read = $this->project . '/storage/read.sqlite';

        $first = Application::boot($this->project);
        $migrate = withIntegrationAppEnv(
            'testing',
            fn (): array => runIntegrationCommand($first, 'db:migrate', ['--generate']),
        );
        $first->shutdown();

        $this->app = Application::boot($this->project);
        $diff = withIntegrationAppEnv('testing', fn (): array => runIntegrationCommand($this->app, 'db:diff'));
        $replicaTables = (new PDO('sqlite:' . $read))
            ->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")
            ->fetchColumn();

        expect($migrate['exitCode'])->toBe(0, $migrate['output'])
            ->and($diff['exitCode'])->toBe(0, $diff['output'])
            ->and($diff['output'])->toContain('No changes detected.')
            ->and($replicaTables)->toBe(0);
    });

    it('rolls back and resets data migrations on the write connection', function (): void {
        $this->project = migrationCommandsStatusesProject();
        $write = $this->project . '/storage/write.sqlite';
        $read = $this->project . '/storage/read.sqlite';

        makeIntegrationDirectory($this->project . '/app/shop/Data');
        file_put_contents(
            $this->project . '/app/shop/Data/001_statuses.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Marko\Database\Connection\ConnectionInterface;
                use Marko\Database\Migration\DataMigration;

                return new class () extends DataMigration
                {
                    public function up(
                        ConnectionInterface $connection,
                    ): void {
                        $this->insert($connection, 'statuses', ['name' => 'draft']);
                    }

                    public function down(
                        ConnectionInterface $connection,
                    ): void {
                        $connection->execute("DELETE FROM statuses WHERE name = 'draft'");
                    }
                };
                PHP,
        );

        $this->app = Application::boot($this->project);

        $count = static function (string $file, string $sql): int {
            return (int) (new PDO('sqlite:' . $file))->query($sql)->fetchColumn();
        };

        $steps = [
            ['db:migrate', [], 1, 2],
            ['db:rollback', ['--force'], 0, 1],
            ['db:migrate', [], 1, 2],
            ['db:reset', ['--force'], null, 0],
        ];

        foreach ($steps as [$command, $arguments, $rows, $records]) {
            $result = withIntegrationAppEnv(
                'testing',
                fn (): array => runIntegrationCommand($this->app, $command, $arguments),
            );

            expect($result['exitCode'])->toBe(0, $command . ":\n" . $result['output'])
                ->and($count($write, 'SELECT COUNT(*) FROM migrations'))->toBe($records);

            if ($rows !== null) {
                expect($count($write, 'SELECT COUNT(*) FROM statuses'))->toBe($rows);
            }
        }

        expect($count($read, "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'"))->toBe(0);
    });

    it('reads the migration status from the write connection', function (): void {
        $this->project = migrationCommandsStatusesProject();
        $read = $this->project . '/storage/read.sqlite';

        $first = Application::boot($this->project);
        $migrate = withIntegrationAppEnv('testing', fn (): array => runIntegrationCommand($first, 'db:migrate'));
        $first->shutdown();

        $this->app = Application::boot($this->project);
        $status = withIntegrationAppEnv('testing', fn (): array => runIntegrationCommand($this->app, 'db:status'));
        $replicaTables = (new PDO('sqlite:' . $read))
            ->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'")
            ->fetchColumn();

        expect($migrate['exitCode'])->toBe(0, $migrate['output'])
            ->and($status['exitCode'])->toBe(0, $status['output'])
            ->and($status['output'])->toContain("Applied Schema Migrations:\n  [1] 20260101000000_create_statuses")
            ->toContain('Schema: 1 applied, 0 pending')
            ->and($replicaTables)->toBe(0);
    });
});
