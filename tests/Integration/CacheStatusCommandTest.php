<?php

declare(strict_types=1);

use Marko\Cache\Command\StatusCommand;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Exceptions\NoDriverException;
use Marko\Cache\File\Driver\FileCacheDriver;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Psr\Clock\ClockInterface;

/**
 * A container wired the way an app with marko/cache and one cache driver package is: the bindings of
 * each module.php, the manifests that tell the driver inspector which package owns a class, and fakes
 * for config and clock.
 *
 * @param list<string> $packages Package folders under packages/ whose module.php bindings and manifests are used
 * @param list<ModuleManifest> $appModules Further modules the driver inspector knows, such as the app's own
 */
function cacheStatusContainer(
    string $cachePath,
    array $packages,
    ?Container $container = null,
    array $appModules = [],
): Container {
    $container ??= new Container();
    $packagesPath = dirname(__DIR__, 2) . '/packages';
    $parser = new ManifestParser();
    $manifests = [];

    foreach ($packages as $package) {
        $manifests[] = $parser->parse("$packagesPath/$package");

        foreach ((require "$packagesPath/$package/module.php")['bindings'] as $interface => $implementation) {
            $container->bind($interface, $implementation);
        }
    }

    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository([...$manifests, ...$appModules]));
    $container->instance(ClockInterface::class, new FakeClock('2026-12-18 12:00:00'));
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'encryption.key' => 'cGFja2FnZS1hcHAtY2FjaGUta2V5LTMyLWJ5dGVzISE=',
        'encryption.cipher' => 'aes-256-gcm',
        'encryption.previous_keys' => [],
        'encryption.aad_fallback' => true,
        'cache.path' => $cachePath,
        'cache.default_ttl' => 3600,
    ]));

    return $container;
}

/**
 * The app's own driver, which replaces the file driver by Preference.
 */
readonly class CacheStatusAppFileCacheDriver extends FileCacheDriver {}

class CacheStatusPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function beforeGet(): ?array
    {
        return null;
    }
}

function cacheStatusTemporaryPath(): string
{
    return sys_get_temp_dir() . '/marko-cache-status-' . bin2hex(random_bytes(8));
}

function cacheStatusRemove(
    string $path,
): void {
    foreach (glob("$path/*") ?: [] as $file) {
        unlink($file);
    }

    if (is_dir($path)) {
        rmdir($path);
    }
}

function cacheStatusRun(
    Container $container,
): string {
    $stream = fopen('php://memory', 'w+');
    $container->get(StatusCommand::class)->execute(new Input(['marko', 'cache:status']), new Output($stream));
    rewind($stream);

    return stream_get_contents($stream);
}

describe('cache:status', function (): void {
    beforeEach(function (): void {
        $this->cachePath = cacheStatusTemporaryPath();
    });

    afterEach(function (): void {
        cacheStatusRemove($this->cachePath);
    });

    it('names the bound file driver with its path and statistics', function (): void {
        $container = cacheStatusContainer($this->cachePath, ['cache', 'cache-file']);
        $container->get(CacheInterface::class)->set('report', 'daily');

        $output = cacheStatusRun($container);

        expect($output)->toContain('Cache Driver: marko/cache-file (Marko\Cache\File\Driver\FileCacheDriver)')
            ->toContain("Cache Path: $this->cachePath")
            ->toContain('Items: 1')
            ->toContain('Total Size: ');
    });

    it('shows no path or file statistics for another driver, even when cache files exist', function (): void {
        $fileContainer = cacheStatusContainer($this->cachePath, ['cache', 'cache-file']);
        $fileContainer->get(CacheInterface::class)->set('report', 'daily');
        $container = cacheStatusContainer($this->cachePath, ['cache', 'cache-array']);

        $output = cacheStatusRun($container);

        expect($output)->toContain('Cache Driver: marko/cache-array (Marko\Cache\Memory\Driver\ArrayCacheDriver)')
            ->not->toContain('Cache Path:')
            ->not->toContain('Items:')
            ->not->toContain('Total Size:');
    });

    it('names an app class that replaces the file driver by Preference and keeps its statistics', function (): void {
        $preferences = new PreferenceRegistry();
        $preferences->register(FileCacheDriver::class, CacheStatusAppFileCacheDriver::class);
        $container = cacheStatusContainer(
            $this->cachePath,
            ['cache', 'cache-file'],
            new Container($preferences),
            [new ModuleManifest(
                name: 'app/cache',
                version: '1.0.0',
                autoload: ['CacheStatusApp' => 'app/cache/src'],
            )],
        );
        $container->get(CacheInterface::class)->set('report', 'daily');

        $output = cacheStatusRun($container);

        expect($container->get(CacheInterface::class))->toBeInstanceOf(CacheStatusAppFileCacheDriver::class)
            ->and($output)->toContain('Cache Driver: app/cache (CacheStatusAppFileCacheDriver)')
            ->toContain("Cache Path: $this->cachePath")
            ->toContain('Items: 1');
    });

    it('throws NoDriverException for cache:status when no cache driver is bound', function (): void {
        $container = cacheStatusContainer($this->cachePath, ['cache']);

        expect(fn (): StatusCommand => $container->get(StatusCommand::class))
            ->toThrow(NoDriverException::class, 'No cache driver installed.');
    });

    it('names the real driver when a plugin intercepts the cache', function (): void {
        $container = new Container();
        $registry = new PluginRegistry();
        $registry->register(new PluginDefinition(
            pluginClass: CacheStatusPlugin::class,
            targetClass: CacheInterface::class,
            beforeMethods: ['get' => ['pluginMethod' => 'beforeGet', 'sortOrder' => 10]],
        ));
        $container->setPluginInterceptor(
            new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
        );
        $container = cacheStatusContainer($this->cachePath, ['cache', 'cache-file'], $container);

        $output = cacheStatusRun($container);

        expect($container->get(CacheInterface::class))->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and($output)->toContain('Cache Driver: marko/cache-file (Marko\Cache\File\Driver\FileCacheDriver)')
            ->toContain("Cache Path: $this->cachePath");
    });
});
