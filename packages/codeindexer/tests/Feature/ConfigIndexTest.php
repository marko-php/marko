<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Contract\IndexCacheInterface;
use Marko\CodeIndexer\ValueObject\ConfigFileEntry;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;

/**
 * Build a temporary project whose config/session.php has a `cookie` section.
 */
function configIndexProject(): string
{
    $base = sys_get_temp_dir() . '/marko-config-index-' . bin2hex(random_bytes(8));

    mkdir($base . '/config', 0755, true);
    file_put_contents(
        $base . '/config/session.php',
        "<?php\n\nreturn [\n    'cookie' => [\n        'name' => 'sid',\n    ],\n];\n",
    );

    return $base;
}

function configIndexCache(
    string $base,
): IndexCache {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ProjectPaths::class, new ProjectPaths($base));

    new BindingRegistry($container)->registerModule(new ManifestParser()->parse(dirname(__DIR__, 2)));

    $cache = $container->get(IndexCacheInterface::class);
    assert($cache instanceof IndexCache);

    return $cache;
}

/**
 * @return list<string>
 */
function configIndexKeys(
    IndexCache $cache,
): array {
    return array_map(
        fn (ConfigKeyEntry $entry): string => $entry->key,
        $cache->getConfigKeys(),
    );
}

function configIndexCleanup(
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
            configIndexCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Config index', function (): void {
    afterEach(function (): void {
        foreach ($this->projects ?? [] as $project) {
            configIndexCleanup($project);
        }
    });

    it('stores every config file with its open prefixes and reads them back from disk', function (): void {
        $base = $this->projects[] = configIndexProject();
        file_put_contents("$base/config/mail.php", "<?php\nreturn [...\$base, 'from' => ['name' => 'x']];\n");

        configIndexCache($base)->build();

        $files = configIndexCache($base)->getConfigFiles();

        expect(array_map(fn (ConfigFileEntry $file): string => $file->name, $files))->toBe(['mail', 'session'])
            ->and($files[0]->openPrefixes)->toBe(['mail'])
            ->and($files[0]->module)->toBe(IndexCache::ROOT_CONFIG_MODULE)
            ->and($files[0]->file)->toBe("$base/config/mail.php")
            ->and($files[1]->openPrefixes)->toBeEmpty()
            ->and(configIndexKeys(configIndexCache($base)))->not->toContain('mail');
    });

    it('rebuilds an index written before config sections were indexed', function (): void {
        $base = $this->projects[] = configIndexProject();

        configIndexCache($base)->build();

        $payload = unserialize((string) file_get_contents("$base/.marko/index.cache"));
        $payload['format'] = 1;
        $payload['configKeys'] = array_values(array_filter(
            $payload['configKeys'],
            fn (ConfigKeyEntry $entry): bool => $entry->key !== 'session.cookie',
        ));
        file_put_contents("$base/.marko/index.cache", serialize($payload));

        expect(configIndexKeys(configIndexCache($base)))->toContain('session.cookie');
    });
});
