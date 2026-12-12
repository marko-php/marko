<?php

declare(strict_types=1);

namespace Marko\Database\SQLite\Tests\Integration\SeederFolders;

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;

/**
 * Build a project whose app module keeps its seeder in src/Seed, next to its other classes.
 */
function seederFoldersProject(): string
{
    $base = createIntegrationProject([
        'core',
        'clock',
        'config',
        'database',
        'database-sqlite',
    ]);
    $namespace = 'SeederFolders' . bin2hex(random_bytes(6));

    makeIntegrationDirectory("$base/config");
    makeIntegrationDirectory("$base/app/blog/src/Seed");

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

    file_put_contents(
        "$base/app/blog/src/Seed/PostSeeder.php",
        <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace\\Seed;

            use Marko\\Database\\Connection\\ConnectionInterface;
            use Marko\\Database\\Seed\\Seeder;
            use Marko\\Database\\Seed\\SeederInterface;

            #[Seeder(name: 'posts')]
            readonly class PostSeeder implements SeederInterface
            {
                public function __construct(
                    private ConnectionInterface \$connection,
                ) {}

                public function run(): void
                {
                    \$this->connection->execute("INSERT INTO seeded_posts (title) VALUES ('Hello')");
                }
            }
            PHP,
    );

    return $base;
}

describe('seeders in src/Seed', function (): void {
    beforeEach(function (): void {
        $this->base = seederFoldersProject();
    });

    afterEach(function (): void {
        removeIntegrationProject($this->base);
    });

    it('runs a seeder from src/Seed with db:seed', function (): void {
        withIntegrationAppEnv('local', function (): void {
            $app = Application::boot($this->base);

            try {
                $connection = $app->container->get(ConnectionInterface::class);
                $connection->execute('CREATE TABLE seeded_posts (title TEXT NOT NULL)');

                $result = runIntegrationCommand($app, 'db:seed');

                expect($result['output'])->toContain('All seeders completed successfully.')
                    ->and($connection->query('SELECT title FROM seeded_posts'))->toBe([['title' => 'Hello']]);
            } finally {
                $app->shutdown();
            }
        });
    });
});
