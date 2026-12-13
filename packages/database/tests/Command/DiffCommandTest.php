<?php

declare(strict_types=1);

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Database\Command\DiffCommand;
use Marko\Database\Diff\DiffCalculator;
use Marko\Database\Diff\SchemaDiff;
use Marko\Database\Diff\TableDiff;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\SchemaBuilder;
use Marko\Database\Exceptions\ExpressionDefaultProbeException;
use Marko\Database\Schema\Column;
use Marko\Database\Schema\Expression;
use Marko\Database\Schema\Index;
use Marko\Database\Schema\IndexType;
use Marko\Database\Schema\SchemaRegistry;
use Marko\Database\Schema\Table;
use Marko\Database\Tests\Command\Fixtures\ExpiringTokenEntity;
use Marko\Database\Tests\Command\Fixtures\PrimaryReadStubConnection;
use Marko\Database\Tests\Command\Fixtures\PrimaryTrackingIntrospector;
use Marko\Database\Tests\Command\Helpers;
use Marko\Database\Tests\Diff\Fixtures\CountingMatcherIntrospector;
use Marko\Database\Tests\Entity\Fixtures\ExtenderFactory\BasicExtenderEntity;
use Marko\Database\Tests\Entity\Fixtures\ExtenderFactory\ExtenderParentEntity;

it('registers as db:diff command via #[Command] attribute', function (): void {
    $reflection = new ReflectionClass(DiffCommand::class);
    $attributes = $reflection->getAttributes(Command::class);

    expect($attributes)->toHaveCount(1)
        ->and($attributes[0]->newInstance()->name)->toBe('db:diff');
});

it('implements CommandInterface', function (): void {
    $reflection = new ReflectionClass(DiffCommand::class);

    expect($reflection->implementsInterface(CommandInterface::class))->toBeTrue();
});

it('discovers entity classes with #[Table] from all modules', function (): void {
    $command = Helpers::createDiffCommand();
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('No changes detected');
});

it('builds schema from entity metadata', function (): void {
    $command = Helpers::createDiffCommand();

    expect($command)->toBeInstanceOf(DiffCommand::class);
});

it('introspects current database state', function (): void {
    $existingTable = new Table(
        name: 'users',
        columns: [
            new Column(name: 'id', type: 'INT', primaryKey: true, autoIncrement: true),
            new Column(name: 'name', type: 'VARCHAR', length: 255),
        ],
        indexes: [],
    );

    // Non-entity tables in the database are left alone (not dropped)
    $command = Helpers::createDiffCommand(tables: ['users' => $existingTable]);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('No changes detected');
});

it('calculates diff between entities and database', function (): void {
    $dbTable = new Table(
        name: 'posts',
        columns: [
            new Column(name: 'id', type: 'INT', primaryKey: true, autoIncrement: true),
            new Column(name: 'title', type: 'VARCHAR', length: 255),
        ],
        indexes: [],
    );

    // Non-entity tables are left alone, so no diff detected
    $command = Helpers::createDiffCommand(tables: ['posts' => $dbTable]);
    ['exitCode' => $exitCode] = Helpers::executeDiffCommand($command);

    expect($exitCode)->toBe(0);
});

it('displays tables to be created', function (): void {
    $diffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff(
                tablesToCreate: [
                    new Table(
                        name: 'posts',
                        columns: [
                            new Column(name: 'id', type: 'INT', primaryKey: true),
                            new Column(name: 'title', type: 'VARCHAR', length: 255),
                        ],
                        indexes: [],
                    ),
                ],
            );
        }
    };

    $command = Helpers::createDiffCommand(diffCalculator: $diffCalculator);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Create table: posts');
});

it('displays tables to be dropped (flagged as destructive)', function (): void {
    $diffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff(
                tablesToDrop: [
                    new Table(
                        name: 'old_users',
                        columns: [
                            new Column(name: 'id', type: 'INT', primaryKey: true),
                        ],
                        indexes: [],
                    ),
                ],
            );
        }
    };

    $command = Helpers::createDiffCommand(diffCalculator: $diffCalculator);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Drop table: old_users')
        ->and($output)->toContain('[DESTRUCTIVE]');
});

it('displays columns to be added', function (): void {
    $diffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff(
                tablesToAlter: [
                    'users' => new TableDiff(
                        tableName: 'users',
                        columnsToAdd: [
                            new Column(name: 'email', type: 'VARCHAR', length: 255),
                        ],
                    ),
                ],
            );
        }
    };

    $command = Helpers::createDiffCommand(diffCalculator: $diffCalculator);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Alter table: users')
        ->and($output)->toContain('Add column: email');
});

it('displays columns to be dropped (flagged as destructive)', function (): void {
    $diffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff(
                tablesToAlter: [
                    'users' => new TableDiff(
                        tableName: 'users',
                        columnsToDrop: [
                            new Column(name: 'legacy_field', type: 'VARCHAR'),
                        ],
                    ),
                ],
            );
        }
    };

    $command = Helpers::createDiffCommand(diffCalculator: $diffCalculator);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Drop column: legacy_field')
        ->and($output)->toContain('[DESTRUCTIVE]');
});

it('displays columns to be modified', function (): void {
    $diffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff(
                tablesToAlter: [
                    'users' => new TableDiff(
                        tableName: 'users',
                        columnsToModify: [
                            'name' => new Column(name: 'name', type: 'VARCHAR', length: 500),
                        ],
                    ),
                ],
            );
        }
    };

    $command = Helpers::createDiffCommand(diffCalculator: $diffCalculator);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Modify column: name');
});

it('displays indexes to be added or dropped', function (): void {
    $diffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff(
                tablesToAlter: [
                    'users' => new TableDiff(
                        tableName: 'users',
                        indexesToAdd: [
                            new Index(name: 'idx_email', columns: ['email'], type: IndexType::Btree),
                        ],
                        indexesToDrop: [
                            new Index(name: 'idx_old', columns: ['old_field'], type: IndexType::Btree),
                        ],
                    ),
                ],
            );
        }
    };

    $command = Helpers::createDiffCommand(diffCalculator: $diffCalculator);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Add index: idx_email')
        ->and($output)->toContain('Drop index: idx_old');
});

it('displays "No changes detected" when in sync', function (): void {
    $diffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff();
        }
    };

    $command = Helpers::createDiffCommand(diffCalculator: $diffCalculator);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('No changes detected');
});

it('excludes migrations table from database schema comparison', function (): void {
    // Simulate a database that has the migrations table (framework table)
    $migrationsTable = new Table(
        name: 'migrations',
        columns: [
            new Column(name: 'name', type: 'VARCHAR', length: 255),
            new Column(name: 'batch', type: 'INT'),
        ],
        indexes: [],
    );

    $command = Helpers::createDiffCommand(tables: ['migrations' => $migrationsTable]);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    // The migrations table should be excluded, so no "Drop table" should appear
    expect($output)->toContain('No changes detected')
        ->and($output)->not->toContain('Drop table: migrations');
});

it('excludes migrations table even when other tables need changes', function (): void {
    // Simulate a database with migrations table and another user table
    $migrationsTable = new Table(
        name: 'migrations',
        columns: [
            new Column(name: 'name', type: 'VARCHAR', length: 255),
            new Column(name: 'batch', type: 'INT'),
        ],
        indexes: [],
    );

    $usersTable = new Table(
        name: 'users',
        columns: [
            new Column(name: 'id', type: 'INT', primaryKey: true),
        ],
        indexes: [],
    );

    $command = Helpers::createDiffCommand(tables: [
        'migrations' => $migrationsTable,
        'users' => $usersTable,
    ]);
    ['output' => $output] = Helpers::executeDiffCommand($command);

    // Non-entity tables (users, migrations) are left alone — not dropped
    expect($output)->toContain('No changes detected')
        ->and($output)->not->toContain('Drop table: users')
        ->and($output)->not->toContain('Drop table: migrations');
});

it('returns 0 when no changes, 1 when changes exist', function (): void {
    // Test return 0 when no changes
    $noDiffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff();
        }
    };

    $commandNoChanges = Helpers::createDiffCommand(diffCalculator: $noDiffCalculator);
    ['exitCode' => $exitCode1] = Helpers::executeDiffCommand($commandNoChanges);

    expect($exitCode1)->toBe(0);

    // Test return 1 when changes exist
    $hasDiffCalculator = new class () extends DiffCalculator
    {
        public function calculate(
            array $entitySchema,
            array $databaseSchema,
        ): SchemaDiff {
            return new SchemaDiff(
                tablesToCreate: [
                    new Table(
                        name: 'new_table',
                        columns: [new Column(name: 'id', type: 'INT', primaryKey: true)],
                        indexes: [],
                    ),
                ],
            );
        }
    };

    $commandWithChanges = Helpers::createDiffCommand(diffCalculator: $hasDiffCalculator);
    ['exitCode' => $exitCode2] = Helpers::executeDiffCommand($commandWithChanges);

    expect($exitCode2)->toBe(1);
});

it('merges extender columns into parent table schema (regression for #66)', function (): void {
    // Build the expected merged schema via the real SchemaRegistry so the
    // introspector stub mirrors exactly what DiffCommand will compute. If
    // DiffCommand bypasses the extender merge, the entity-side schema will
    // be missing the extender's `extra` column and DiffCalculator will
    // report it as a destructive drop.
    $registry = new SchemaRegistry(
        new EntityMetadataFactory(),
        new SchemaBuilder(),
    );
    $registry->registerEntities([ExtenderParentEntity::class, BasicExtenderEntity::class]);
    $mergedTables = $registry->getTables();

    expect($mergedTables['users']->columns)->toHaveCount(2);

    $command = Helpers::createDiffCommand(
        tables: $mergedTables,
        entities: [ExtenderParentEntity::class, BasicExtenderEntity::class],
    );

    ['output' => $output, 'exitCode' => $exitCode] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('No changes detected')
        ->and($exitCode)->toBe(0);
});

/**
 * The tokens table as the database reports it after the entity created it.
 */
function storedTokensTable(
    Expression $expiresAtDefault,
): Table {
    return new Table(name: 'tokens', columns: [
        new Column(name: 'id', type: 'integer', primaryKey: true, autoIncrement: true),
        new Column(name: 'expires_at', type: 'timestamp', default: $expiresAtDefault),
    ]);
}

it('reports no changes when the database stores the entity expression default in its own spelling', function (): void {
    $introspector = new CountingMatcherIntrospector(
        fn (): bool => true,
        ['tokens' => storedTokensTable(new Expression("(now() + '1 day'::interval)"))],
    );

    $command = Helpers::createDiffCommand(entities: [ExpiringTokenEntity::class], introspector: $introspector);
    ['output' => $output, 'exitCode' => $exitCode] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('No changes detected.')
        ->and($exitCode)->toBe(0)
        ->and($introspector->probes)->toBe([
            ['table' => 'tokens', 'column' => 'expires_at', 'sql' => "now() + interval '1 day'"],
        ]);
});

it('reports the column as modified when the database stores a different expression', function (): void {
    $introspector = new CountingMatcherIntrospector(
        fn (): bool => false,
        ['tokens' => storedTokensTable(new Expression("(now() + '7 days'::interval)"))],
    );

    $command = Helpers::createDiffCommand(entities: [ExpiringTokenEntity::class], introspector: $introspector);
    ['output' => $output, 'exitCode' => $exitCode] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Modify column: expires_at')
        ->and($exitCode)->toBe(1);
});

it(
    'fails loudly with the probe error naming the column when the database rejects the expression',
    function (): void {
        $introspector = new CountingMatcherIntrospector(
            function (string $table, string $column, Expression $expression): bool {
                throw ExpressionDefaultProbeException::rejected($table, $column, $expression->sql, 'syntax error');
            },
            ['tokens' => storedTokensTable(new Expression("(now() + '7 days'::interval)"))],
        );

        $command = Helpers::createDiffCommand(entities: [ExpiringTokenEntity::class], introspector: $introspector);

        expect(fn () => Helpers::executeDiffCommand($command))
            ->toThrow(
                ExpressionDefaultProbeException::class,
                "The database rejected the default expression \"now() + interval '1 day'\" of column 'tokens.expires_at'",
            );
    },
);

it('reads the schema and probes expression defaults inside onPrimary()', function (): void {
    $connection = new PrimaryReadStubConnection();
    $introspector = new PrimaryTrackingIntrospector(
        $connection,
        fn (): bool => true,
        ['tokens' => storedTokensTable(new Expression("(now() + '1 day'::interval)"))],
    );

    $command = Helpers::createDiffCommand(
        entities: [ExpiringTokenEntity::class],
        introspector: $introspector,
        connection: $connection,
    );
    ['output' => $output, 'exitCode' => $exitCode] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('No changes detected.')
        ->and($exitCode)->toBe(0)
        ->and(array_column($introspector->reads, 'call'))
        ->toBe(['getTables', 'getTable', 'matchesStoredDefault'])
        ->and(array_column($introspector->reads, 'onPrimary'))->toBe([true, true, true]);
});

it('reports the changes of the primary and exits with 1', function (): void {
    $connection = new PrimaryReadStubConnection();
    $command = Helpers::createDiffCommand(
        entities: [ExpiringTokenEntity::class],
        connection: $connection,
    );
    ['output' => $output, 'exitCode' => $exitCode] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Create table: tokens')
        ->and($exitCode)->toBe(1)
        ->and($connection->primaryCalls)->toBe(1);
});

it('runs directly on a connection without replicas', function (): void {
    $command = Helpers::createDiffCommand(
        entities: [ExpiringTokenEntity::class],
        connection: Helpers::createStubConnection(),
    );
    ['output' => $output, 'exitCode' => $exitCode] = Helpers::executeDiffCommand($command);

    expect($output)->toContain('Create table: tokens')
        ->and($exitCode)->toBe(1);
});
