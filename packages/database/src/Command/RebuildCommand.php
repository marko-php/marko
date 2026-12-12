<?php

declare(strict_types=1);

namespace Marko\Database\Command;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Exceptions\ModuleException;
use Marko\Database\Exceptions\MigrationException;
use Marko\Database\Migration\DataMigrator;
use Marko\Database\Migration\Migrator;

/** @noinspection PhpUnused */
#[Command(
    name: 'db:rebuild',
    description: 'Reset and re-run all migrations (clean slate)',
    flags: ['force'],
    destructive: true,
)]
readonly class RebuildCommand implements CommandInterface
{
    public function __construct(
        private Migrator $migrator,
        private DestructiveCommandGuard $destructiveCommandGuard,
        private ?DataMigrator $dataMigrator = null,
    ) {}

    /**
     * @throws ModuleException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $refusal = $this->destructiveCommandGuard->check(
            'db:rebuild',
            'drops every table and re-runs all migrations',
            $input,
            $output,
        );

        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $this->assertNoDataMigrationWouldBeLost();

            // Reset (rollback all migrations)
            $output->writeLine('Resetting database...');
            $rolledBack = $this->migrator->reset();

            foreach ($rolledBack as $migration) {
                $output->writeLine("  Rolled back: $migration");
            }

            if ($rolledBack === []) {
                $output->writeLine('  No migrations to rollback.');
            }

            // Re-run all migrations
            $output->writeLine('');
            $output->writeLine('Running migrations...');
            $applied = $this->migrator->migrate();

            foreach ($applied as $migration) {
                $output->writeLine("  Migrated: $migration");
            }

            $dataApplied = $this->dataMigrator?->migrate() ?? [];

            foreach ($dataApplied as $migration) {
                $output->writeLine("  Data migrated: $migration");
            }

            if (
                $applied === []
                && $dataApplied === []
            ) {
                $output->writeLine('  No migrations to run.');
            }

            $output->writeLine('');
            $output->writeLine('Database rebuilt successfully.');

            return 0;
        } catch (MigrationException $e) {
            $output->writeLine("Error: {$e->getMessage()}");

            return 1;
        }
    }

    /**
     * Without a DataMigrator the reset would remove the rows of recorded data migrations and never restore them.
     *
     * @throws MigrationException
     */
    private function assertNoDataMigrationWouldBeLost(): void
    {
        if ($this->dataMigrator !== null) {
            return;
        }

        $dataMigrations = array_diff($this->migrator->getApplied(), $this->migrator->getMigrationNames());

        if ($dataMigrations !== []) {
            throw MigrationException::dataMigrationsWithoutDataMigrator(array_values($dataMigrations));
        }
    }
}
