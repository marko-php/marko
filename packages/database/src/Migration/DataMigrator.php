<?php

declare(strict_types=1);

namespace Marko\Database\Migration;

use Closure;
use Error;
use Marko\Core\Exceptions\ModuleException;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Exceptions\MigrationException;
use Throwable;

/**
 * Orchestrates data migration execution.
 *
 * Data migrations run in production and are tracked alongside
 * schema migrations in the same migrations table.
 */
class DataMigrator
{
    private bool $tableCreated = false;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly MigrationRepository $repository,
        private readonly DataMigrationDiscovery $discovery,
        private readonly MigrationTransaction $migrationTransaction = new MigrationTransaction(),
    ) {}

    /**
     * Run all pending data migrations.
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

        foreach ($pending as $migration) {
            $this->runMigration(
                $migration,
                fn () => $this->repository->record($this->connection, $migration['name'], $batch),
            );
            $applied[] = $migration['name'];
        }

        return $applied;
    }

    /**
     * Get all applied data migrations.
     *
     * @return array<string>
     */
    public function getApplied(): array
    {
        $this->ensureTable();

        return $this->repository->getApplied($this->connection);
    }

    /**
     * Get all pending data migrations.
     *
     * @return array<array{name: string, path: string, source: string}>
     * @throws MigrationException|ModuleException
     */
    public function getPending(): array
    {
        $this->ensureTable();

        return $this->getPendingInternal();
    }

    /**
     * Get the names of all discovered data migrations, without touching the database.
     *
     * @return array<string>
     * @throws MigrationException|ModuleException
     */
    public function getMigrationNames(): array
    {
        return array_column($this->discovery->discover(), 'name');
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
     * @return array<array{name: string, path: string, source: string}>
     * @throws MigrationException|ModuleException
     */
    private function getPendingInternal(): array
    {
        $applied = $this->repository->getApplied($this->connection);
        $all = $this->discovery->discover();

        $pending = array_filter(
            $all,
            fn (array $migration): bool => !in_array($migration['name'], $applied, true),
        );

        return array_values($pending);
    }

    /**
     * Run a single migration.
     *
     * @param array{name: string, path: string, source: string} $migration
     * @param Closure(): void $bookkeeping Runs after the migration, in the same transaction when there is one
     * @throws Error|MigrationException|ModuleException If migration fails
     */
    private function runMigration(
        array $migration,
        Closure $bookkeeping,
    ): void {
        $name = $migration['name'];
        $instance = $this->loadMigration($migration);

        $this->migrationTransaction->run(
            $name,
            $instance,
            $this->connection,
            function () use ($instance, $bookkeeping): void {
                $instance->up($this->connection);

                $bookkeeping();
            },
        );
    }

    /**
     * Require the migration file and check it returns a data migration.
     *
     * @param array{name: string, path: string, source: string} $migration
     * @throws MigrationException If the file is missing, fails to load or returns something else
     */
    private function loadMigration(
        array $migration,
    ): DataMigration {
        $name = $migration['name'];

        if (!file_exists($migration['path'])) {
            throw MigrationException::migrationNotFound($name);
        }

        try {
            $instance = require $migration['path'];
        } catch (Throwable $e) {
            throw MigrationException::migrationFailed(migrationName: $name, error: $e->getMessage(), previous: $e);
        }

        if (!$instance instanceof DataMigration) {
            throw MigrationException::invalidMigration($name);
        }

        return $instance;
    }
}
