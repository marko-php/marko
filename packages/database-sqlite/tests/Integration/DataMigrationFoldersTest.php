<?php

declare(strict_types=1);

namespace Marko\Database\SQLite\Tests\Integration\DataMigrationFolders;

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;

/**
 * Build a project whose app module keeps data migrations in src/Data, next to its other classes.
 *
 * @param array<string, string> $files File name in src/Data => the expression the file returns
 */
function dataMigrationFoldersProject(
    array $files,
): string {
    $base = createIntegrationProject([
        'core',
        'clock',
        'config',
        'database',
        'database-sqlite',
    ]);
    $namespace = 'DataMigrationFolders' . bin2hex(random_bytes(6));

    makeIntegrationDirectory("$base/config");
    makeIntegrationDirectory("$base/app/blog/src/Data");

    file_put_contents(
        "$base/config/database.php",
        <<<'PHP'
            <?php

            return ['driver' => 'sqlite', 'database' => ':memory:'];
            PHP,
    );

    file_put_contents(
        "$base/app/blog/composer.json",
        json_encode([
            'name' => 'app/blog',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    foreach ($files as $name => $returned) {
        file_put_contents("$base/app/blog/src/Data/$name", "<?php\n\nreturn $returned;\n");
    }

    return $base;
}

/**
 * Run db:migrate in production, so no schema migration files are generated.
 *
 * @return array{exitCode: int, output: string, rows: list<array<string, mixed>>}
 */
function dataMigrationFoldersMigrate(
    string $base,
): array {
    return withIntegrationAppEnv('production', function () use ($base): array {
        $app = Application::boot($base);

        try {
            $result = runIntegrationCommand($app, 'db:migrate');
            $tables = $app->container->get(ConnectionInterface::class)
                ->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'blog_statuses'");
            $rows = $tables === []
                ? []
                : $app->container->get(ConnectionInterface::class)->query('SELECT name FROM blog_statuses');

            return [...$result, 'rows' => $rows];
        } finally {
            $app->shutdown();
        }
    });
}

describe('data migrations in src/Data', function (): void {
    afterEach(function (): void {
        removeIntegrationProject($this->base);
    });

    it('applies a data migration from src/Data with db:migrate', function (): void {
        $this->base = dataMigrationFoldersProject([
            '001_statuses.php' => <<<'PHP'
                new class () extends Marko\Database\Migration\DataMigration
                {
                    public function up(
                        Marko\Database\Connection\ConnectionInterface $connection,
                    ): void {
                        $connection->execute('CREATE TABLE blog_statuses (name TEXT NOT NULL)');
                        $this->insert($connection, 'blog_statuses', ['name' => 'draft']);
                    }

                    public function down(
                        Marko\Database\Connection\ConnectionInterface $connection,
                    ): void {
                        $connection->execute('DROP TABLE blog_statuses');
                    }
                }
                PHP,
        ]);

        $result = dataMigrationFoldersMigrate($this->base);

        expect($result['exitCode'])->toBe(0, $result['output'])
            ->and($result['output'])->not->toContain('Nothing to migrate.')
            ->and($result['rows'])->toBe([['name' => 'draft']]);
    });

    it('runs db:migrate with marko/debugbar installed', function (): void {
        $this->base = createIntegrationProject([
            'core',
            'cli',
            'clock',
            'config',
            'routing',
            'log',
            'log-file',
            'view',
            'view-latte',
            'database',
            'database-sqlite',
            'debugbar',
        ]);
        makeIntegrationDirectory("$this->base/config");
        file_put_contents(
            "$this->base/config/database.php",
            "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
        );

        $result = dataMigrationFoldersMigrate($this->base);

        expect($result['exitCode'])->toBe(0, $result['output'])
            ->and($result['output'])->toContain('Nothing to migrate.');
    });

    it(
        'fails db:migrate with the invalid migration error when a file in src/Data returns something else',
        function (): void {
            $this->base = dataMigrationFoldersProject([
                '001_wrong.php' => "['not' => 'a migration']",
            ]);

            $result = dataMigrationFoldersMigrate($this->base);

            expect($result['exitCode'])->toBe(1, $result['output'])
                ->and($result['output'])->toContain("Migration '001_wrong' is invalid");
        },
    );
});
