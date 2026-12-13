<?php

declare(strict_types=1);

namespace Marko\Database\Command;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Exceptions\ModuleException;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Connection\PrimaryReadInterface;
use Marko\Database\Exceptions\MigrationException;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Database\Migration\DataMigrator;
use Marko\Database\Migration\MigrationRepository;
use Marko\Database\Migration\Migrator;

/** @noinspection PhpUnused */
#[Command(name: 'db:status', description: 'Show migration status')]
readonly class StatusCommand implements CommandInterface
{
    public function __construct(
        private Migrator $migrator,
        private DataMigrator $dataMigrator,
        private MigrationRepository $repository,
        private ConnectionInterface $connection,
        private ?IntrospectorInterface $introspector = null,
    ) {}

    /**
     * @throws MigrationException|ModuleException|QueryException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        // Schema migrations
        $recorded = $this->readRecorded();
        $recordedNames = array_column($recorded, 'name');
        $schemaNames = $this->migrator->getMigrationNames();
        $schemaApplied = array_values(array_filter(
            $recorded,
            fn (array $migration): bool => in_array($migration['name'], $schemaNames, true),
        ));
        $schemaPending = array_values(array_diff($schemaNames, $recordedNames));

        // Data migrations
        $dataNames = $this->dataMigrator->getMigrationNames();
        $dataApplied = array_column(array_filter(
            $recorded,
            fn (array $migration): bool => !in_array($migration['name'], $schemaNames, true)
                && in_array($migration['name'], $dataNames, true),
        ), 'name');
        $dataPending = array_values(array_diff($dataNames, $recordedNames));

        $missing = array_values(array_filter(
            $recorded,
            fn (array $migration): bool => !in_array($migration['name'], $schemaNames, true)
                && !in_array($migration['name'], $dataNames, true),
        ));

        $schemaAppliedCount = count($schemaApplied);
        $schemaPendingCount = count($schemaPending);
        $dataAppliedCount = count($dataApplied);
        $dataPendingCount = count($dataPending);
        $missingCount = count($missing);

        $totalApplied = $schemaAppliedCount + $dataAppliedCount + $missingCount;
        $totalPending = $schemaPendingCount + $dataPendingCount;

        // No migrations at all
        if (
            $totalApplied === 0
            && $totalPending === 0
        ) {
            $output->writeLine('No migrations found.');

            return 0;
        }

        // Show applied schema migrations
        if ($schemaAppliedCount > 0) {
            $output->writeLine('Applied Schema Migrations:');

            foreach ($schemaApplied as $migration) {
                $output->writeLine("  [{$migration['batch']}] {$migration['name']}");
            }

            $output->writeLine('');
        }

        // Show pending schema migrations
        if ($schemaPendingCount > 0) {
            $output->writeLine('Pending Schema Migrations:');

            foreach ($schemaPending as $name) {
                $output->writeLine("  $name");
            }

            $output->writeLine('');
        }

        // Show applied data migrations
        if ($dataAppliedCount > 0) {
            $output->writeLine('Applied Data Migrations:');

            foreach ($dataApplied as $name) {
                $output->writeLine("  $name");
            }

            $output->writeLine('');
        }

        // Show pending data migrations
        if ($dataPendingCount > 0) {
            $output->writeLine('Pending Data Migrations:');

            foreach ($dataPending as $name) {
                $output->writeLine("  $name");
            }

            $output->writeLine('');
        }

        // Show recorded migrations whose file is gone
        if ($missingCount > 0) {
            $output->writeLine('Applied Migrations Without a File:');

            foreach ($missing as $migration) {
                $output->writeLine("  [{$migration['batch']}] {$migration['name']}");
            }

            $output->writeLine('');
        }

        // Show summary
        if ($totalPending === 0) {
            $output->writeLine('All migrations applied.');
            $output->writeLine('');
        }

        $output->writeLine("Schema: $schemaAppliedCount applied, $schemaPendingCount pending");
        $output->writeLine("Data: $dataAppliedCount applied, $dataPendingCount pending");

        if ($missingCount > 0) {
            $output->writeLine("Missing: $missingCount applied without a file");
        }

        return 0;
    }

    /**
     * Read the recorded migrations without creating the migrations table.
     *
     * The rows are read before the introspector is asked: the PostgreSQL introspector only knows the `public`
     * schema, while the migrations table follows the role's search_path, so it can report a table that exists
     * as missing. Only when the read fails does the introspector decide whether the table is missing.
     *
     * On a read/write connection the reads run on the primary: the command writes nothing, so a lagging
     * replica without the table would otherwise show every migration as pending.
     *
     * @return array<array{name: string, batch: int}>
     * @throws QueryException
     */
    private function readRecorded(): array
    {
        $read = function (): array {
            try {
                return $this->repository->getAppliedWithBatch($this->connection);
            } catch (QueryException $exception) {
                if ($this->tableMissing()) {
                    return [];
                }

                throw $exception;
            }
        };

        return $this->connection instanceof PrimaryReadInterface
            ? $this->connection->onPrimary($read)
            : $read();
    }

    private function tableMissing(): bool
    {
        return $this->introspector !== null
            && !$this->introspector->tableExists('migrations');
    }
}
