<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Path\ProjectPaths;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;
use Marko\PageCache\Command\StatusCommand;
use Marko\PageCache\Contracts\PageCacheInterface;
use Marko\PageCache\Exceptions\NoDriverException;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Psr\Clock\ClockInterface;

class PageCacheStatusLookupPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function beforeLookup(): ?array
    {
        return null;
    }
}

/**
 * A container wired the way an app with marko/page-cache is. The page cache file driver's bindings are
 * only added when $withDriver is true.
 */
function pageCacheStatusContainer(
    bool $withDriver = true,
    bool $withPlugin = false,
): Container {
    $packages = dirname(__DIR__, 2) . '/packages';
    $parser = new ManifestParser();
    $container = new Container();

    if ($withPlugin) {
        $registry = new PluginRegistry();
        $registry->register(new PluginDefinition(
            pluginClass: PageCacheStatusLookupPlugin::class,
            targetClass: PageCacheInterface::class,
            beforeMethods: ['lookup' => ['pluginMethod' => 'beforeLookup', 'sortOrder' => 10]],
        ));
        $container->setPluginInterceptor(
            new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
        );
    }

    $modules = [$parser->parse("$packages/page-cache")];

    if ($withDriver) {
        $driver = $parser->parse("$packages/page-cache-file");
        $modules[] = $driver;

        $module = require "$packages/page-cache-file/module.php";

        foreach ($module['bindings'] as $interface => $implementation) {
            $container->bind($interface, $implementation);
        }
    }

    $container->instance(ContainerInterface::class, $container);
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository($modules));
    $container->instance(ClockInterface::class, new FakeClock());
    $container->instance(ProjectPaths::class, new ProjectPaths(sys_get_temp_dir()));
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'page-cache.path' => 'storage/page-cache',
        'page-cache.default_ttl' => 3600,
        'page-cache.max_variants_per_path' => 1000,
        'page-cache.trusted_hosts' => [],
    ]));

    return $container;
}

function pageCacheStatusOutput(
    Container $container,
): string {
    $stream = fopen('php://memory', 'r+');
    $container->get(StatusCommand::class)->execute(
        new Input(['bin/marko', 'page-cache:status']),
        new Output($stream),
    );

    rewind($stream);
    $written = stream_get_contents($stream);
    fclose($stream);

    return $written;
}

it('names the bound page cache driver and the storage path', function (): void {
    $written = pageCacheStatusOutput(pageCacheStatusContainer());

    expect($written)->toContain('Driver: marko/page-cache-file (Marko\PageCache\File\Driver\FilePageCacheDriver)')
        ->toContain('Path: storage/page-cache');
});

it('names the real driver when a plugin intercepts the page cache', function (): void {
    $container = pageCacheStatusContainer(withPlugin: true);

    expect($container->get(PageCacheInterface::class))->toBeInstanceOf(PluginInterceptedInterface::class);

    $written = pageCacheStatusOutput($container);

    expect($written)->toContain('Driver: marko/page-cache-file (Marko\PageCache\File\Driver\FilePageCacheDriver)');
});

it('throws NoDriverException for page-cache:status when no page cache driver is bound', function (): void {
    pageCacheStatusOutput(pageCacheStatusContainer(withDriver: false));
})->throws(NoDriverException::class);
