<?php

declare(strict_types=1);

namespace Marko\Database\Tests\Command;

use Marko\Core\Command\ConfirmationPrompterInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Environment\AppEnvironment;
use Marko\Core\Path\ProjectPaths;
use Marko\Database\Command\DestructiveCommandGuard;
use Marko\Database\Command\DiffCommand;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\StatementInterface;
use Marko\Database\Diff\DiffCalculator;
use Marko\Database\Diff\ExpressionDefaultCanonicalizer;
use Marko\Database\Entity\EntityDiscovery;
use Marko\Database\Entity\EntityMetadataFactory;
use Marko\Database\Entity\SchemaBuilder;
use Marko\Database\Exceptions\MigrationException;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Database\Migration\DataMigrator;
use Marko\Database\Migration\Migrator;
use Marko\Database\Schema\SchemaRegistry;
use Marko\Database\Schema\Table;
use Marko\Testing\Fake\FakeConfirmationPrompter;

/**
 * Command test helpers.
 */
final class Helpers
{
    /**
     * Helper to capture command output.
     *
     * @return array{stream: resource, output: Output}
     */
    public static function createOutputStream(): array
    {
        $stream = fopen('php://memory', 'r+');

        return [
            'stream' => $stream,
            'output' => new Output($stream),
        ];
    }

    /**
     * Helper to get output content from stream.
     *
     * @param resource $stream
     */
    public static function getOutputContent(
        mixed $stream,
    ): string {
        rewind($stream);

        return stream_get_contents($stream);
    }

    /**
     * Helper to create a stub EntityDiscovery.
     *
     * @param array<class-string> $entities
     */
    public static function createStubEntityDiscovery(
        array $entities = [],
    ): EntityDiscovery {
        /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
        return new class ($entities) extends EntityDiscovery
        {
            /** @noinspection PhpMissingParentConstructorInspection */
            public function __construct(
                private readonly array $entities,
            ) {}

            public function discoverInVendor(
                string $vendorPath,
            ): array {
                return $this->entities;
            }

            public function discoverInModules(
                string $modulesPath,
            ): array {
                return [];
            }

            public function discoverInApp(
                string $appPath,
            ): array {
                return [];
            }
        };
    }

    /**
     * Helper to create a stub IntrospectorInterface.
     *
     * @param array<string, Table> $tables
     */
    public static function createStubIntrospector(
        array $tables = [],
    ): IntrospectorInterface {
        return new readonly class ($tables) implements IntrospectorInterface
        {
            /**
             * @param array<string, Table> $tables
             */
            public function __construct(
                private array $tables,
            ) {}

            public function getTables(): array
            {
                return array_keys($this->tables);
            }

            public function getTable(
                string $name,
            ): ?Table {
                return $this->tables[$name] ?? null;
            }

            public function tableExists(
                string $name,
            ): bool {
                return isset($this->tables[$name]);
            }

            public function getColumns(
                string $table,
            ): array {
                return $this->tables[$table]?->columns ?? [];
            }

            public function getIndexes(
                string $table,
            ): array {
                return $this->tables[$table]?->indexes ?? [];
            }

            public function getForeignKeys(
                string $table,
            ): array {
                return $this->tables[$table]?->foreignKeys ?? [];
            }

            public function getPrimaryKey(
                string $table,
            ): array {
                foreach ($this->getColumns($table) as $column) {
                    if ($column->primaryKey) {
                        return [$column->name];
                    }
                }

                return [];
            }
        };
    }

    /**
     * Helper to create a stub ConnectionInterface.
     */
    public static function createStubConnection(): ConnectionInterface
    {
        return new class () implements ConnectionInterface
        {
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
                return [];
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
                return new class () implements StatementInterface
                {
                    public function execute(
                        array $bindings = [],
                    ): bool {
                        return true;
                    }

                    public function fetchAll(): array
                    {
                        return [];
                    }

                    public function fetch(): ?array
                    {
                        return null;
                    }

                    public function rowCount(): int
                    {
                        return 0;
                    }
                };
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
                return '"' . str_replace('"', '""', $identifier) . '"';
            }
        };
    }

    /**
     * Helper to create a DiffCommand with standard dependencies.
     *
     * @param array<string, Table> $tables Tables for introspector
     * @param array<class-string>  $entities Entity classes for discovery
     * @param IntrospectorInterface|null $introspector Replaces the stub built from $tables
     * @param ConnectionInterface|null $connection The connection the command reads on
     */
    public static function createDiffCommand(
        ?DiffCalculator $diffCalculator = null,
        array $tables = [],
        array $entities = [],
        ?IntrospectorInterface $introspector = null,
        ?ConnectionInterface $connection = null,
    ): DiffCommand {
        $introspector ??= self::createStubIntrospector($tables);

        return new DiffCommand(
            discovery: self::createStubEntityDiscovery($entities),
            introspector: $introspector,
            schemaRegistry: new SchemaRegistry(new EntityMetadataFactory(), new SchemaBuilder()),
            diffCalculator: $diffCalculator ?? new DiffCalculator(),
            paths: new ProjectPaths('/test'),
            expressionDefaultCanonicalizer: new ExpressionDefaultCanonicalizer($introspector),
            connection: $connection,
        );
    }

    /**
     * Helper to execute a DiffCommand and return the output.
     *
     * @return array{output: string, exitCode: int}
     */
    public static function executeDiffCommand(
        DiffCommand $command,
    ): array {
        ['stream' => $stream, 'output' => $output] = self::createOutputStream();
        $input = new Input(['marko', 'db:diff']);

        $exitCode = $command->execute($input, $output);
        $result = self::getOutputContent($stream);

        return ['output' => $result, 'exitCode' => $exitCode];
    }

    /**
     * Create a DestructiveCommandGuard for an environment name (null leaves the environment unset).
     */
    public static function createDestructiveCommandGuard(
        ?string $environment,
        ?ConfirmationPrompterInterface $confirmationPrompter = null,
    ): DestructiveCommandGuard {
        return new DestructiveCommandGuard(
            appEnvironment: new AppEnvironment($environment === null ? [] : ['APP_ENV' => $environment]),
            confirmationPrompter: $confirmationPrompter ?? new FakeConfirmationPrompter(interactive: false),
        );
    }

    /**
     * Create a Migrator stub that records reset() and migrate() calls.
     *
     * @param array<string> $migrated The names migrate() reports as applied
     * @param array<string> $applied The names getApplied() reports as recorded
     * @param array<string> $migrationNames The names getMigrationNames() lists as schema migrations
     * @return Migrator&object{resetCalled: bool, migrateCalled: bool}
     */
    public static function createResettingMigrator(
        array $migrated = ['2024_01_01_000000_create_posts'],
        array $applied = [],
        array $migrationNames = [],
    ): Migrator {
        /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
        return new class ($migrated, $applied, $migrationNames) extends Migrator
        {
            public bool $resetCalled = false;

            public bool $migrateCalled = false;

            /**
             * @param array<string> $migrated
             * @param array<string> $applied
             * @param array<string> $migrationNames
             * @noinspection PhpMissingParentConstructorInspection
             */
            public function __construct(
                private readonly array $migrated,
                private readonly array $applied,
                private readonly array $migrationNames,
            ) {}

            public function getApplied(): array
            {
                return $this->applied;
            }

            public function getMigrationNames(): array
            {
                return $this->migrationNames;
            }

            public function reset(): array
            {
                $this->resetCalled = true;

                return ['2024_01_01_000000_create_posts'];
            }

            public function migrate(): array
            {
                $this->migrateCalled = true;

                return $this->migrated;
            }
        };
    }

    /**
     * Create a DataMigrator stub that records its migrate() call.
     *
     * @param array<string> $migrated The names migrate() reports as applied
     * @param ?MigrationException $failure Thrown by migrate() after the call is recorded
     * @return DataMigrator&object{migrateCalled: bool}
     */
    public static function createRecordingDataMigrator(
        array $migrated = [],
        ?MigrationException $failure = null,
    ): DataMigrator {
        /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
        return new class ($migrated, $failure) extends DataMigrator
        {
            public bool $migrateCalled = false;

            /**
             * @param array<string> $migrated
             * @noinspection PhpMissingParentConstructorInspection
             */
            public function __construct(
                private readonly array $migrated,
                private readonly ?MigrationException $failure,
            ) {}

            public function migrate(): array
            {
                $this->migrateCalled = true;

                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return $this->migrated;
            }
        };
    }
}
