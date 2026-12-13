<?php

declare(strict_types=1);

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Path\ProjectPaths;
use Marko\Database\Command\StatusCommand;
use Marko\Database\Exceptions\QueryException;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Database\Migration\DataMigrator;
use Marko\Database\Migration\MigrationRepository;
use Marko\Database\Migration\Migrator;
use Marko\Database\Tests\Command\Helpers;
use PHPUnit\Framework\MockObject\Stub;

/**
 * Get the standard migration file content for testing.
 */
function getStatusMigrationContent(): string
{
    return <<<'PHP'
<?php
declare(strict_types=1);
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Migration\Migration;
return new class () extends Migration {
    public function up(ConnectionInterface $connection): void {}
    public function down(ConnectionInterface $connection): void {}
};
PHP;
}

/**
 * Test context for StatusCommand tests.
 */
final class StatusTestContext
{
    public function __construct(
        public string $migrationsPath,
        public StatusCommand $command,
    ) {}

    /**
     * Execute the command and return output.
     *
     * @return array{output: string, exitCode: int}
     */
    public function execute(): array
    {
        ['stream' => $stream, 'output' => $output] = Helpers::createOutputStream();
        $input = new Input(['marko', 'db:status']);

        $exitCode = $this->command->execute($input, $output);
        $result = Helpers::getOutputContent($stream);

        return ['output' => $result, 'exitCode' => $exitCode];
    }

    /**
     * Clean up the test context.
     */
    public function cleanup(): void
    {
        $files = glob($this->migrationsPath . '/*.php');
        if ($files) {
            array_map('unlink', $files);
        }
        rmdir($this->migrationsPath);
        $databasePath = dirname($this->migrationsPath);
        rmdir($databasePath);
        rmdir(dirname($databasePath));
    }
}

/**
 * Create a stub DataMigrator for status testing.
 *
 * @param array<array{name: string, path: string, source: string}> $pendingMigrations
 * @param array<string> $appliedMigrations
 */
function createStatusDataMigratorStub(
    array $pendingMigrations = [],
    array $appliedMigrations = [],
): DataMigrator {
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    return new class ($pendingMigrations, $appliedMigrations) extends DataMigrator
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(
            private readonly array $pendingMigrations,
            private readonly array $appliedMigrations,
        ) {}

        public function migrate(): array
        {
            return array_column($this->pendingMigrations, 'name');
        }

        public function getPending(): array
        {
            return $this->pendingMigrations;
        }

        public function getApplied(): array
        {
            return $this->appliedMigrations;
        }

        public function getMigrationNames(): array
        {
            return [...array_column($this->pendingMigrations, 'name'), ...$this->appliedMigrations];
        }
    };
}

/**
 * Set up a StatusCommand test with the given configuration.
 *
 * @param array<string> $migrationFiles Files that exist on disk
 * @param array<array{name: string, batch: int}> $appliedWithBatch Migrations marked as applied with batch
 * @param MigrationRepository&Stub $repository The stub repository
 * @param array<array{name: string, path: string, source: string}> $dataPending Pending data migrations
 * @param array<string> $dataApplied Applied data migrations
 * @param IntrospectorInterface|null $introspector Asked about the migrations table when the rows cannot be read
 */
function setupStatusTest(
    array $migrationFiles,
    array $appliedWithBatch,
    MigrationRepository&Stub $repository,
    array $dataPending = [],
    array $dataApplied = [],
    ?IntrospectorInterface $introspector = null,
): StatusTestContext {
    $basePath = sys_get_temp_dir() . '/marko_status_test_' . bin2hex(random_bytes(8));
    $migrationsPath = $basePath . '/database/migrations';
    mkdir($migrationsPath, 0777, true);

    $content = getStatusMigrationContent();
    foreach ($migrationFiles as $name) {
        file_put_contents($migrationsPath . '/' . $name . '.php', $content);
    }

    $dataBatch = max([0, ...array_column($appliedWithBatch, 'batch')]) + 1;
    $appliedWithBatch = [
        ...$appliedWithBatch,
        ...array_map(fn (string $name): array => ['name' => $name, 'batch' => $dataBatch], $dataApplied),
    ];
    $applied = array_column($appliedWithBatch, 'name');

    $repository->method('createTable');
    $repository->method('getAppliedWithBatch')->willReturn($appliedWithBatch);
    $repository->method('getApplied')->willReturn($applied);

    $connection = Helpers::createStubConnection();
    $paths = new ProjectPaths($basePath);
    $migrator = new Migrator($connection, $repository, $paths);
    $dataMigrator = createStatusDataMigratorStub($dataPending, $dataApplied);
    $command = new StatusCommand($migrator, $dataMigrator, $repository, $connection, $introspector);

    return new StatusTestContext($migrationsPath, $command);
}

/**
 * The lines listed under a heading of the db:status output, up to the next blank line.
 *
 * @return list<string>
 */
function statusCommandSection(
    string $output,
    string $heading,
): array {
    $lines = explode("\n", $output);
    $start = array_search($heading, $lines, true);

    if ($start === false) {
        return [];
    }

    $section = [];

    foreach (array_slice($lines, $start + 1) as $line) {
        if (trim($line) === '') {
            break;
        }

        $section[] = trim($line);
    }

    return $section;
}

it('registers as db:status command via #[Command] attribute', function (): void {
    $reflection = new ReflectionClass(StatusCommand::class);
    $attributes = $reflection->getAttributes(Command::class);

    expect($attributes)->toHaveCount(1)
        ->and($attributes[0]->newInstance()->name)->toBe('db:status');
});

it('implements CommandInterface', function (): void {
    $reflection = new ReflectionClass(StatusCommand::class);

    expect($reflection->implementsInterface(CommandInterface::class))->toBeTrue();
});

it('shows list of applied migrations with batch number', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [
            '2024_01_01_000000_create_users_table',
            '2024_01_02_000000_create_posts_table',
        ],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
            ['name' => '2024_01_02_000000_create_posts_table', 'batch' => 2],
        ],
        repository: $this->createStub(MigrationRepository::class),
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->toContain('2024_01_01_000000_create_users_table')
        ->and($output)->toContain('1')
        ->and($output)->toContain('2024_01_02_000000_create_posts_table')
        ->and($output)->toContain('2');

    $ctx->cleanup();
});

it('shows list of pending migrations', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [
            '2024_01_01_000000_create_users_table',
            '2024_01_02_000000_create_posts_table',
            '2024_01_03_000000_create_comments_table',
        ],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
        ],
        repository: $this->createStub(MigrationRepository::class),
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->toContain('2024_01_02_000000_create_posts_table')
        ->and($output)->toContain('2024_01_03_000000_create_comments_table')
        ->and($output)->toContain('Pending');

    $ctx->cleanup();
});

it('shows total count of applied migrations', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [
            '2024_01_01_000000_create_users_table',
            '2024_01_02_000000_create_posts_table',
            '2024_01_03_000000_create_comments_table',
        ],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
            ['name' => '2024_01_02_000000_create_posts_table', 'batch' => 2],
        ],
        repository: $this->createStub(MigrationRepository::class),
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->toContain('Schema: 2 applied, 1 pending');

    $ctx->cleanup();
});

it('shows total count of pending migrations', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [
            '2024_01_01_000000_create_users_table',
            '2024_01_02_000000_create_posts_table',
            '2024_01_03_000000_create_comments_table',
        ],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
        ],
        repository: $this->createStub(MigrationRepository::class),
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->toContain('Schema: 1 applied, 2 pending');

    $ctx->cleanup();
});

it('shows "No migrations found" when migrations directory empty', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [],
        appliedWithBatch: [],
        repository: $this->createStub(MigrationRepository::class),
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->toContain('No migrations found');

    $ctx->cleanup();
});

it('shows "All migrations applied" when no pending migrations', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [
            '2024_01_01_000000_create_users_table',
            '2024_01_02_000000_create_posts_table',
        ],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
            ['name' => '2024_01_02_000000_create_posts_table', 'batch' => 2],
        ],
        repository: $this->createStub(MigrationRepository::class),
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->toContain('All migrations applied');

    $ctx->cleanup();
});

it('returns 0 exit code on success', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [],
        appliedWithBatch: [],
        repository: $this->createStub(MigrationRepository::class),
    );

    ['exitCode' => $exitCode] = $ctx->execute();

    expect($exitCode)->toBe(0);

    $ctx->cleanup();
});

it('shows data migration status', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [],
        appliedWithBatch: [],
        repository: $this->createStub(MigrationRepository::class),
        dataPending: [
            ['name' => '001_seed_countries', 'path' => '/app/Data/001_seed_countries.php', 'source' => 'app/core'],
        ],
        dataApplied: ['000_seed_initial'],
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->toContain('Applied Data Migrations:')
        ->and($output)->toContain('000_seed_initial')
        ->and($output)->toContain('Pending Data Migrations:')
        ->and($output)->toContain('001_seed_countries')
        ->and($output)->toContain('Data: 1 applied, 1 pending');

    $ctx->cleanup();
});

it('shows both schema and data migration summary', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [
            '2024_01_01_000000_create_users_table',
        ],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
        ],
        repository: $this->createStub(MigrationRepository::class),
        dataApplied: ['001_seed_countries'],
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->toContain('Schema: 1 applied, 0 pending')
        ->and($output)->toContain('Data: 1 applied, 0 pending')
        ->and($output)->toContain('All migrations applied');

    $ctx->cleanup();
});

it('lists an applied schema migration only under schema migrations', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: ['2024_01_01_000000_create_users_table'],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
        ],
        repository: $this->createStub(MigrationRepository::class),
        dataApplied: ['001_seed_countries'],
    );

    ['output' => $output] = $ctx->execute();

    expect(statusCommandSection($output, 'Applied Schema Migrations:'))
        ->toBe(['[1] 2024_01_01_000000_create_users_table'])
        ->and(statusCommandSection($output, 'Applied Data Migrations:'))->toBe(['001_seed_countries'])
        ->and(statusCommandSection($output, 'Applied Migrations Without a File:'))->toBeEmpty();

    $ctx->cleanup();
});

it('lists a recorded migration whose file is gone', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: ['2024_01_01_000000_create_users_table'],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
            ['name' => '2024_01_02_000000_deleted_table', 'batch' => 2],
        ],
        repository: $this->createStub(MigrationRepository::class),
        dataApplied: ['001_seed_countries'],
    );

    ['output' => $output, 'exitCode' => $exitCode] = $ctx->execute();

    expect($exitCode)->toBe(0)
        ->and(statusCommandSection($output, 'Applied Migrations Without a File:'))
        ->toBe(['[2] 2024_01_02_000000_deleted_table'])
        ->and(statusCommandSection($output, 'Applied Schema Migrations:'))
        ->toBe(['[1] 2024_01_01_000000_create_users_table'])
        ->and(statusCommandSection($output, 'Applied Data Migrations:'))->toBe(['001_seed_countries'])
        ->and($output)->toContain('Missing: 1 applied without a file')
        ->toContain('Schema: 1 applied, 0 pending')
        ->toContain('Data: 1 applied, 0 pending');

    $ctx->cleanup();
});

it('does not show "No migrations found" when only a recorded migration has no file', function (): void {
    $ctx = setupStatusTest(
        migrationFiles: [],
        appliedWithBatch: [
            ['name' => '2024_01_02_000000_deleted_table', 'batch' => 1],
        ],
        repository: $this->createStub(MigrationRepository::class),
    );

    ['output' => $output] = $ctx->execute();

    expect($output)->not->toContain('No migrations found')
        ->toContain('[1] 2024_01_02_000000_deleted_table');

    $ctx->cleanup();
});

it('lists applied migrations when the introspector does not find the migrations table', function (): void {
    $introspector = $this->createStub(IntrospectorInterface::class);
    $introspector->method('tableExists')->willReturn(false);
    $ctx = setupStatusTest(
        migrationFiles: ['2024_01_01_000000_create_users_table'],
        appliedWithBatch: [
            ['name' => '2024_01_01_000000_create_users_table', 'batch' => 1],
        ],
        repository: $this->createStub(MigrationRepository::class),
        introspector: $introspector,
    );

    ['output' => $output] = $ctx->execute();

    expect(statusCommandSection($output, 'Applied Schema Migrations:'))
        ->toBe(['[1] 2024_01_01_000000_create_users_table'])
        ->and(statusCommandSection($output, 'Pending Schema Migrations:'))->toBeEmpty();

    $ctx->cleanup();
});

it('fails when the recorded migrations cannot be read although the table exists', function (): void {
    $exception = new QueryException('permission denied for table migrations');
    $repository = $this->createStub(MigrationRepository::class);
    $repository->method('getAppliedWithBatch')->willThrowException($exception);
    $introspector = $this->createStub(IntrospectorInterface::class);
    $introspector->method('tableExists')->willReturn(true);
    $ctx = setupStatusTest(
        migrationFiles: ['2024_01_01_000000_create_users_table'],
        appliedWithBatch: [],
        repository: $repository,
        introspector: $introspector,
    );

    try {
        $ctx->execute();
        $thrown = null;
    } catch (QueryException $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBe($exception);

    $ctx->cleanup();
});
