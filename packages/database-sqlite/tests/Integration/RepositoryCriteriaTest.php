<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use Marko\Core\Application;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Database\Entity\Entity;
use Marko\Database\Exceptions\RepositoryException;
use Marko\Database\Repository\Repository;

#[Table('criteria_notes')]
class CriteriaNote extends Entity
{
    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 50)]
    public string $title = '';

    /** @noinspection PhpUnused - Entity property accessed via reflection */
    #[Column(length: 50)]
    public ?string $note = null;
}

/**
 * @extends Repository<CriteriaNote>
 */
class CriteriaNoteRepository extends Repository
{
    protected const string ENTITY_CLASS = CriteriaNote::class;
}

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an
 * in-memory SQLite database, for booting a real application.
 */
function criteriaProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-criteria-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app", 0755, true);

    foreach (['core', 'clock', 'database', 'database-sqlite'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );

    return $base;
}

/**
 * Delete a project built by criteriaProject(). Symlinks are unlinked, never followed.
 */
function criteriaCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            criteriaCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Create the table and seed three notes whose note column is NULL through the booted application's connection.
 */
function criteriaSeed(
    Application $app,
): void {
    $connection = $app->container->get(ConnectionInterface::class);

    $connection->execute(
        'CREATE TABLE criteria_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title VARCHAR(50) NOT NULL, note VARCHAR(50))',
    );

    foreach (['one', 'two', 'three'] as $title) {
        $connection->execute('INSERT INTO criteria_notes (title) VALUES (?)', [$title]);
    }
}

describe('Repository criteria on a booted container', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = criteriaProject();
        $this->app = Application::boot($this->base);
        criteriaSeed($this->app);
        $this->notes = $this->app->container->get(CriteriaNoteRepository::class);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        criteriaCleanup($this->base);

        foreach ($this->savedEnv as $key => [$env, $process]) {
            unset($_ENV[$key]);
            putenv($key);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($process !== false) {
                putenv("$key=$process");
            }
        }
    });

    it('rejects null and empty criteria on a repository from a booted container', function (string $method): void {
        $nullFailure = null;
        $emptyFailure = null;

        try {
            $this->notes->{$method}(['note' => null]);
        } catch (RepositoryException $exception) {
            $nullFailure = $exception;
        }

        try {
            $this->notes->{$method}([]);
        } catch (RepositoryException $exception) {
            $emptyFailure = $exception;
        }

        expect($nullFailure)->toBeInstanceOf(RepositoryException::class)
            ->and($emptyFailure)->toBeInstanceOf(RepositoryException::class)
            ->and($this->notes->query()->whereNull('note')->count())->toBe(3);
    })->with(['findBy', 'findOneBy', 'existsBy']);
});
