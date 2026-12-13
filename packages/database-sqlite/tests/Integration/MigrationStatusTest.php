<?php

declare(strict_types=1);

namespace Marko\Database\SQLite\Tests\Integration\MigrationStatus;

use Closure;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;

const SCHEMA_FILE = <<<'PHP'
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

const DATA_FILE = <<<'PHP'
    <?php

    declare(strict_types=1);

    use Marko\Database\Connection\ConnectionInterface;
    use Marko\Database\Migration\DataMigration;

    return new class () extends DataMigration
    {
        public function up(
            ConnectionInterface $connection,
        ): void {
            $this->insert($connection, 'post_statuses', ['name' => 'draft']);
        }

        public function down(
            ConnectionInterface $connection,
        ): void {
            $connection->execute("DELETE FROM post_statuses WHERE name = 'draft'");
        }
    };
    PHP;

/**
 * Build a project with a schema migration and a data migration under app/blog/Data.
 */
function migrationStatusProject(): string
{
    $base = createIntegrationProject([
        'core',
        'clock',
        'config',
        'database',
        'database-sqlite',
    ]);

    makeIntegrationDirectory("$base/config");
    makeIntegrationDirectory("$base/database/migrations");
    makeIntegrationDirectory("$base/app/blog/Data");

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );
    file_put_contents("$base/database/migrations/20260101000000_create_post_statuses.php", SCHEMA_FILE);
    file_put_contents(
        "$base/app/blog/composer.json",
        json_encode([
            'name' => 'app/blog',
            'autoload' => ['psr-4' => ['MigrationStatus' . bin2hex(random_bytes(6)) . '\\' => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );
    file_put_contents("$base/app/blog/Data/001_post_statuses.php", DATA_FILE);

    return $base;
}

/**
 * Boot the project in the testing environment and hand the app to the callback, then shut it down.
 *
 * @template T
 * @param Closure(Application): T $callback
 * @return T
 */
function withMigrationStatusApp(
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
 * The lines listed under a heading of the db:status output, up to the next blank line.
 *
 * @return list<string>
 */
function statusSection(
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

function migrationsTableExists(
    Application $app,
): bool {
    $rows = $app->container->get(ConnectionInterface::class)
        ->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'migrations'");

    return $rows !== [];
}

describe('db:status lists each migration once', function (): void {
    afterEach(function (): void {
        removeIntegrationProject($this->base);
    });

    it('lists an applied data migration only under data migrations', function (): void {
        $this->base = migrationStatusProject();

        withMigrationStatusApp($this->base, function (Application $app): void {
            runIntegrationCommand($app, 'db:migrate');
            $status = runIntegrationCommand($app, 'db:status');

            expect($status['exitCode'])->toBe(0, $status['output'])
                ->and(statusSection($status['output'], 'Applied Data Migrations:'))->toBe(['001_post_statuses'])
                ->and(statusSection($status['output'], 'Applied Schema Migrations:'))
                ->toBe(['[1] 20260101000000_create_post_statuses'])
                ->and($status['output'])->toContain('Schema: 1 applied, 0 pending')
                ->toContain('Data: 1 applied, 0 pending');
        });
    });

    it('lists everything as pending before the first migration', function (): void {
        $this->base = migrationStatusProject();

        withMigrationStatusApp($this->base, function (Application $app): void {
            $status = runIntegrationCommand($app, 'db:status');

            expect($status['exitCode'])->toBe(0, $status['output'])
                ->and(statusSection($status['output'], 'Pending Schema Migrations:'))
                ->toBe(['20260101000000_create_post_statuses'])
                ->and(statusSection($status['output'], 'Pending Data Migrations:'))->toBe(['001_post_statuses'])
                ->and($status['output'])->toContain('Schema: 0 applied, 1 pending')
                ->toContain('Data: 0 applied, 1 pending')
                ->and(migrationsTableExists($app))->toBeFalse();
        });
    });
});
