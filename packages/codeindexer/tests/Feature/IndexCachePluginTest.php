<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;

/**
 * A project whose vendor/marko/* link to this monorepo, with one app module that plugs
 * IndexCacheInterface.
 */
function indexCachePluginProject(): string
{
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $base = sys_get_temp_dir() . "/marko-index-cache-plugin-$id";
    $namespace = "IndexCachePlugin$id";
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/modules", 0755, true);
    mkdir($src, 0755, true);

    foreach (['core', 'codeindexer'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents("$base/app/shop/module.php", "<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n");
    file_put_contents("$src/HasPlugin.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\CodeIndexer\\Contract\\IndexCacheInterface;
        use Marko\\Core\\Attributes\\After;
        use Marko\\Core\\Attributes\\Plugin;

        #[Plugin(target: IndexCacheInterface::class)]
        class HasPlugin
        {
            #[After]
            public function has(
                bool \$result,
            ): bool {
                return \$result;
            }
        }
        PHP);

    return $base;
}

/**
 * Delete a project built by indexCachePluginProject(). Symlinks are unlinked, never followed.
 */
function indexCachePluginCleanup(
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
            indexCachePluginCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('A plugin on IndexCacheInterface', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
    });

    afterEach(function (): void {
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

        if ($this->base !== null) {
            indexCachePluginCleanup($this->base);
        }
    });

    it('rebuilds the index when a plugin targets IndexCacheInterface', function (): void {
        $this->base = indexCachePluginProject();

        $stream = fopen('php://memory', 'w+');
        $exitCode = Application::boot($this->base)->commandRunner->run(
            'indexer:rebuild',
            new Input(['marko', 'indexer:rebuild']),
            new Output($stream),
        );

        expect($exitCode)->toBe(0)
            ->and(is_file($this->base . '/.marko/index.cache'))->toBeTrue();
    });
});
