<?php

declare(strict_types=1);

namespace Marko\Database\Sqlite\Tests\Integration;

use App\InferredTypes\Entity\Item;
use App\InferredTypes\Level;
use App\InferredTypes\Repository\ItemRepository;
use DateTimeImmutable;
use DateTimeZone;
use Marko\Core\Application;
use Marko\Database\Introspection\IntrospectorInterface;
use Marko\Testing\Console\TestConsole;

/**
 * Build a project whose vendor/marko/* link to this monorepo and whose app/ links to the
 * fixture app module, with an in-memory SQLite database, for booting a real application.
 */
function inferredTypesProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-inferred-types-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['core', 'clock', 'database', 'database-sqlite'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    symlink("$root/packages/database-sqlite/tests/Fixtures/InferredColumnTypesApp", "$base/app");

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );

    return $base;
}

/**
 * Delete a project built by inferredTypesProject(). Symlinks are unlinked, never followed.
 */
function inferredTypesCleanup(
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
            inferredTypesCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Inferred column types', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = inferredTypesProject();
        $this->app = Application::boot($this->base);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        inferredTypesCleanup($this->base);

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

    it('migrates, saves and reads an entity with an undeclared datetime and an int-backed enum', function (): void {
        TestConsole::forApplication($this->app)->run('db:migrate', ['--generate'])->assertSuccessful();

        $startsAt = new DateTimeImmutable('2026-01-02 03:04:05', new DateTimeZone('UTC'));
        $item = new Item();
        $item->startsAt = $startsAt;
        $item->level = Level::High;

        $repository = $this->app->container->get(ItemRepository::class);
        $repository->save($item);

        /** @var Item $found */
        $found = $repository->find($item->id);

        $columns = [];

        foreach ($this->app->container->get(IntrospectorInterface::class)->getColumns('inferred_items') as $column) {
            $columns[$column->name] = $column->type;
        }

        expect($found->level)->toBe(Level::High)
            ->and($found->startsAt->getTimestamp())->toBe($startsAt->getTimestamp())
            ->and($columns['starts_at'])->toBe('datetime')
            ->and($columns['level'])->toBe('integer');
    });

    it('diffs empty after migrating those columns', function (): void {
        $console = TestConsole::forApplication($this->app);

        $console->run('db:migrate', ['--generate'])->assertSuccessful();
        $console->run('db:diff')->assertSuccessful()->assertOutputContains('No changes detected.');
    });
});
