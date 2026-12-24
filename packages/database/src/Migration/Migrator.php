<?php

declare(strict_types=1);

namespace Marko\Database\Migration;

use Closure;
use Error;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Path\ProjectPaths;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Exceptions\MigrationException;
use Throwable;

/**
 * Orchestrates migration execution.
 */
class Migrator
{
    private bool $tableCreated = false;

    private readonly string $migrationsPath;

    private readonly DataMigrationDiscovery $dataMigrationDiscovery;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly MigrationRepository $repository,
        ProjectPaths $paths,
        private readonly MigrationTransaction $migrationTransaction = new MigrationTransaction(),
        ?DataMigrationDiscovery $dataMigrationDiscovery = null,
    ) {
        $this->migrationsPath = $paths->database . '/migrations';
        $this->dataMigrationDiscovery = $dataMigrationDiscovery ?? new DataMigrationDiscovery($paths);
    }

    /**
     * Run all pending migrations.
     *
     * @return array<string> List of applied migration names
     * @throws Error|MigrationException|ModuleException If a migration fails
     */
    public function migrate(): array
    {
        $this->ensureTable();

        $pending = $this->getPendingInternal();

        if (empty($pending)) {
            return [];
        }

        $batch = $this->repository->getNextBatchNumber($this->connection);
        $applied = [];

        foreach ($pending as $name) {
            $this->runMigration(
                ['name' => $name, 'path' => $this->migrationsPath . '/' . $name . '.php', 'data' => false],
                'up',
                fn () => $this->repository->record($this->connection, $name, $batch),
            );
            $applied[] = $name;
        }

        return $applied;
    }

    /**
     * Rollback the last batch of migrations.
     *
     * @return array<string> List of rolled back migration names
     * @throws Error|MigrationException|ModuleException If a rollback fails
     */
    public function rollback(): array
    {
        $this->ensureTable();

        $migrations = $this->repository->getLastBatchMigrations($this->connection);
        $resolved = $this->resolveMigrations($migrations);
        $rolledBack = [];

        foreach ($resolved as $migration) {
            $this->runMigration(
                $migration,
                'down',
                fn () => $this->repository->delete($this->connection, $migration['name']),
            );
            $rolledBack[] = $migration['name'];
        }

        return $rolledBack;
    }

    /**
     * Reset the database by rolling back all migrations.
     *
     * @return array<string> List of rolled back migration names
     * @throws Error|MigrationException|ModuleException If a rollback fails
     */
    public function reset(): array
    {
        $this->ensureTable();

        $applied = array_reverse($this->repository->getAppliedWithBatch($this->connection));
        $rolledBack = [];

        // Newest batch first; usort is stable, so names stay descending within a batch
        usort($applied, fn (array $a, array $b): int => (int) $b['batch'] <=> (int) $a['batch']);

        $migrations = array_column($applied, 'name');
        $resolved = $this->resolveMigrations($migrations);

        foreach ($resolved as $migration) {
            $this->runMigration(
                $migration,
                'down',
                fn () => $this->repository->delete($this->connection, $migration['name']),
            );
            $rolledBack[] = $migration['name'];
        }

        return $rolledBack;
    }

    /**
     * Get all applied migrations.
     *
     * @return array<string>
     */
    public function getApplied(): array
    {
        $this->ensureTable();

        return $this->repository->getApplied($this->connection);
    }

    /**
     * Get all pending migrations.
     *
     * @return array<string>
     */
    public function getPending(): array
    {
        $this->ensureTable();

        return $this->getPendingInternal();
    }

    /**
     * Get all migration file names from the migrations directory.
     *
     * @return array<string>
     */
    public function getMigrationNames(): array
    {
        if (!is_dir($this->migrationsPath)) {
            return [];
        }

        $files = glob($this->migrationsPath . '/*.php');

        if ($files === false) {
            return [];
        }

        $names = array_map(
            pathinfo(?, PATHINFO_FILENAME),
            $files,
        );

        sort($names);

        return $names;
    }

    /**
     * Ensure the migrations table exists.
     */
    private function ensureTable(): void
    {
        if ($this->tableCreated) {
            return;
        }

        $this->repository->createTable($this->connection);
        $this->tableCreated = true;
    }

    /**
     * Internal method to get pending migrations (assumes table exists).
     *
     * @return array<string>
     */
    private function getPendingInternal(): array
    {
        $applied = $this->repository->getApplied($this->connection);
        $all = $this->getMigrationNames();

        $pending = array_diff($all, $applied);

        // Sort to ensure order
        sort($pending);

        return $pending;
    }

    /**
     * Resolve every name read from the migrations table to a migration file.
     *
     * Names come from the database, so they are never trusted to build a path: each path comes from a directory
     * scan, of the migrations directory or of the data migrations. All names are resolved before any migration
     * runs, so a bad row aborts the whole rollback instead of leaving it half done.
     *
     * @param array<string> $names
     * @return list<array{name: string, path: string, data: bool}>
     * @throws MigrationException|ModuleException If a name is not a plain file name, or no such migration file exists
     */
    private function resolveMigrations(
        array $names,
    ): array {
        $known = $this->getMigrationNames();
        $resolved = [];
        $discovered = null;

        foreach ($names as $name) {
            if (
                str_contains($name, '/')
                || str_contains($name, '\\')
                || str_contains($name, '..')
                || str_contains($name, "\0")
            ) {
                throw MigrationException::invalidMigrationName($name);
            }

            if (in_array($name, $known, true)) {
                $resolved[] = ['name' => $name, 'path' => $this->migrationsPath . '/' . $name . '.php', 'data' => false];

                continue;
            }

            $discovered ??= $this->dataMigrationDiscovery->discover();
            $matches = array_values(array_filter(
                $discovered,
                fn (array $data): bool => $data['name'] === $name,
            ));

            if ($matches === []) {
                throw MigrationException::migrationNotFound(migrationName: $name, searchedLocations: [
                    $this->migrationsPath,
                    ...$this->dataMigrationDiscovery->searchedLocations(),
                ]);
            }

            if (count($matches) > 1) {
                throw MigrationException::ambiguousDataMigration(
                    migrationName: $name,
                    paths: array_column($matches, 'path'),
                );
            }

            $resolved[] = ['name' => $name, 'path' => $matches[0]['path'], 'data' => true];
        }

        return $resolved;
    }

    /**
     * Run a single migration.
     *
     * @param array{name: string, path: string, data: bool} $migrationFile
     * @param Closure(): void $bookkeeping Runs after the migration, in the same transaction when there is one
     * @throws Error|MigrationException|ModuleException If migration fails
     */
    private function runMigration(
        array $migrationFile,
        string $direction,
        Closure $bookkeeping,
    ): void {
        $migration = $this->loadMigration($migrationFile);

        $this->migrationTransaction->run(
            $migrationFile['name'],
            $migration,
            $this->connection,
            function () use ($migration, $direction, $bookkeeping): void {
                if ($direction === 'up') {
                    $migration->up($this->connection);
                } else {
                    $migration->down($this->connection);
                }

                $bookkeeping();
            },
        );
    }

    /**
     * Require the migration file and check it returns a migration.
     *
     * @param array{name: string, path: string, data: bool} $migrationFile
     * @throws MigrationException If the file is missing, fails to load or returns something else
     */
    private function loadMigration(
        array $migrationFile,
    ): Migration {
        ['name' => $name, 'path' => $path] = $migrationFile;

        if (!file_exists($path)) {
            throw MigrationException::migrationNotFound($name);
        }

        try {
            $migration = require $path;
        } catch (Throwable $e) {
            throw MigrationException::migrationFailed(migrationName: $name, error: $e->getMessage(), previous: $e);
        }

        $expected = $migrationFile['data'] ? DataMigration::class : Migration::class;

        if (!$migration instanceof $expected) {
            throw MigrationException::invalidMigration($name);
        }

        return $migration;
    }
}
