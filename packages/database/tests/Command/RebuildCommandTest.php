<?php

declare(strict_types=1);

use Marko\Core\Attributes\Command;
use Marko\Core\Command\ConfirmationPrompterInterface;
use Marko\Core\Command\Input;
use Marko\Database\Command\RebuildCommand;
use Marko\Database\Exceptions\MigrationException;
use Marko\Database\Migration\DataMigrator;
use Marko\Database\Migration\Migrator;
use Marko\Database\Tests\Command\Helpers;
use Marko\Testing\Fake\FakeConfirmationPrompter;

/**
 * @param array<string> $arguments
 * @return array{exitCode: int, output: string}
 */
function executeRebuildCommand(
    Migrator $migrator,
    ?string $environment,
    array $arguments = ['marko', 'db:rebuild'],
    ?ConfirmationPrompterInterface $prompter = null,
    ?DataMigrator $dataMigrator = null,
): array {
    return runRebuildCommand(
        new RebuildCommand(
            migrator: $migrator,
            destructiveCommandGuard: Helpers::createDestructiveCommandGuard($environment, $prompter),
            dataMigrator: $dataMigrator ?? Helpers::createRecordingDataMigrator(),
        ),
        $arguments,
    );
}

/**
 * @param array<string> $arguments
 * @return array{exitCode: int, output: string}
 */
function runRebuildCommand(
    RebuildCommand $command,
    array $arguments = ['marko', 'db:rebuild'],
): array {
    ['stream' => $stream, 'output' => $output] = Helpers::createOutputStream();

    $exitCode = $command->execute(new Input($arguments), $output);

    return ['exitCode' => $exitCode, 'output' => Helpers::getOutputContent($stream)];
}

it('declares force as a value-less flag', function (): void {
    $attribute = new ReflectionClass(RebuildCommand::class)->getAttributes(Command::class)[0]->newInstance();

    expect($attribute->flags)->toBe(['force']);
});

it('refuses production even with --force', function (?string $environment): void {
    $migrator = Helpers::createResettingMigrator();

    $result = executeRebuildCommand($migrator, $environment, ['marko', 'db:rebuild', '--force']);

    expect($result['exitCode'])->toBe(1)
        ->and($result['output'])->toContain("db:rebuild cannot be run in the 'production' environment")
        ->and($migrator->resetCalled)->toBeFalse()
        ->and($migrator->migrateCalled)->toBeFalse();
})->with(['production', null]);

it('runs in development and testing', function (string $environment): void {
    $migrator = Helpers::createResettingMigrator();

    $result = executeRebuildCommand($migrator, $environment);

    expect($result['exitCode'])->toBe(0)
        ->and($result['output'])->toContain('Database rebuilt successfully.')
        ->and($migrator->resetCalled)->toBeTrue()
        ->and($migrator->migrateCalled)->toBeTrue();
})->with(['local', 'testing']);

it(
    'refuses staging and an unknown environment without --force, naming the environment and the flag',
    function (string $environment): void {
        $migrator = Helpers::createResettingMigrator();

        $result = executeRebuildCommand($migrator, $environment);

        expect($result['exitCode'])->toBe(1)
            ->and($result['output'])->toContain(
                "db:rebuild is refused in the '$environment' environment without --force",
            )
            ->and($migrator->resetCalled)->toBeFalse();
    },
)->with(['staging', 'prodution']);

it('runs in staging with --force when nobody can answer', function (): void {
    $migrator = Helpers::createResettingMigrator();

    $result = executeRebuildCommand($migrator, 'staging', ['marko', 'db:rebuild', '--force']);

    expect($result['exitCode'])->toBe(0)
        ->and($migrator->resetCalled)->toBeTrue()
        ->and($migrator->migrateCalled)->toBeTrue();
});

it('asks for confirmation with --force when interactive', function (bool $answer): void {
    $migrator = Helpers::createResettingMigrator();
    $prompter = new FakeConfirmationPrompter(answers: [$answer]);

    $result = executeRebuildCommand($migrator, 'staging', ['marko', 'db:rebuild', '--force'], $prompter);

    $prompter->assertAsked(
        "db:rebuild drops every table and re-runs all migrations in the 'staging' environment. Continue?",
    );
    expect($result['exitCode'])->toBe(0)
        ->and($migrator->resetCalled)->toBe($answer);
})->with([true, false]);

it('runs the data migrations after the schema migrations and prints their names', function (): void {
    $migrator = Helpers::createResettingMigrator();
    $dataMigrator = Helpers::createRecordingDataMigrator(['001_post_statuses', '002_more_statuses']);

    $result = executeRebuildCommand($migrator, 'local', dataMigrator: $dataMigrator);

    expect($result['exitCode'])->toBe(0)
        ->and($dataMigrator->migrateCalled)->toBeTrue()
        ->and($result['output'])->toContain('  Data migrated: 001_post_statuses')
        ->toContain('  Data migrated: 002_more_statuses')
        ->and(strpos($result['output'], 'Migrated: 2024_01_01_000000_create_posts'))
        ->toBeLessThan(strpos($result['output'], 'Data migrated: 001_post_statuses'));
});

it(
    'says there is nothing to run only when neither schema nor data migrations ran',
    function (array $schema, array $data, bool $saysNothing): void {
        $result = executeRebuildCommand(
            Helpers::createResettingMigrator($schema),
            'local',
            dataMigrator: Helpers::createRecordingDataMigrator($data),
        );

        expect($result['exitCode'])->toBe(0)
            ->and(str_contains($result['output'], '  No migrations to run.'))->toBe($saysNothing, $result['output']);
    },
)->with([
    'neither ran' => [[], [], true],
    'only a data migration ran' => [[], ['001_post_statuses'], false],
    'only a schema migration ran' => [['2024_01_01_000000_create_posts'], [], false],
]);

it('does not run data migrations when the command is refused', function (): void {
    $dataMigrator = Helpers::createRecordingDataMigrator(['001_post_statuses']);

    $result = executeRebuildCommand(
        Helpers::createResettingMigrator(),
        'production',
        ['marko', 'db:rebuild', '--force'],
        dataMigrator: $dataMigrator,
    );

    expect($result['exitCode'])->toBe(1)
        ->and($result['output'])->not->toContain('Data migrated')
        ->and($dataMigrator->migrateCalled)->toBeFalse();
});

it('refuses to rebuild without a data migrator when data migrations are recorded', function (): void {
    $migrator = Helpers::createResettingMigrator(
        applied: ['2024_01_01_000000_create_posts', '001_post_statuses'],
        migrationNames: ['2024_01_01_000000_create_posts'],
    );

    $result = runRebuildCommand(new RebuildCommand(
        migrator: $migrator,
        destructiveCommandGuard: Helpers::createDestructiveCommandGuard('local'),
    ));

    expect($result['exitCode'])->toBe(1)
        ->and($result['output'])->toContain('001_post_statuses')
        ->toContain('DataMigrator')
        ->not->toContain('2024_01_01_000000_create_posts')
        ->and($migrator->resetCalled)->toBeFalse();
});

it('rebuilds without a data migrator when no data migration is recorded', function (): void {
    $migrator = Helpers::createResettingMigrator(
        applied: ['2024_01_01_000000_create_posts'],
        migrationNames: ['2024_01_01_000000_create_posts'],
    );

    $result = runRebuildCommand(new RebuildCommand(
        migrator: $migrator,
        destructiveCommandGuard: Helpers::createDestructiveCommandGuard('local'),
    ));

    expect($result['exitCode'])->toBe(0)
        ->and($result['output'])->toContain('Database rebuilt successfully.')
        ->and($migrator->resetCalled)->toBeTrue();
});

it('fails when a data migration fails', function (): void {
    $dataMigrator = Helpers::createRecordingDataMigrator(
        failure: new MigrationException(
            message: 'Data migration 001_post_statuses failed',
            context: '',
            suggestion: '',
        ),
    );

    $result = executeRebuildCommand(Helpers::createResettingMigrator(), 'local', dataMigrator: $dataMigrator);

    expect($result['exitCode'])->toBe(1)
        ->and($result['output'])->toContain('Error: Data migration 001_post_statuses failed')
        ->not->toContain('Database rebuilt successfully.')
        ->and(strpos($result['output'], '  Migrated: 2024_01_01_000000_create_posts'))
        ->toBeInt()
        ->toBeLessThan(strpos($result['output'], 'Error: Data migration 001_post_statuses failed'));
});
