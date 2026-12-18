<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Id\RandomUuidGenerator;
use Marko\Core\Id\UuidGeneratorInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginInterceptedInterface;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Queue\Command\StatusCommand;
use Marko\Queue\Exceptions\NoDriverException;
use Marko\Queue\QueueInterface;
use Marko\Queue\Sync\SyncQueue;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;
use Psr\Clock\ClockInterface;

class QueueStatusSizePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function beforeSize(): ?array
    {
        return null;
    }
}

/**
 * A container wired the way an app with the given packages is, marko/queue and marko/queue-sync by default.
 *
 * @param list<string> $packageNames
 */
function queueStatusContainer(
    bool $withPlugin = false,
    array $packageNames = ['queue', 'queue-sync'],
): Container {
    $packages = dirname(__DIR__, 2) . '/packages';
    $container = new Container();

    if ($withPlugin) {
        $registry = new PluginRegistry();
        $registry->register(new PluginDefinition(
            pluginClass: QueueStatusSizePlugin::class,
            targetClass: QueueInterface::class,
            beforeMethods: ['size' => ['pluginMethod' => 'beforeSize', 'sortOrder' => 10]],
        ));
        $container->setPluginInterceptor(
            new PluginInterceptor($container, $registry, new InterceptorClassGenerator()),
        );
    }

    $container->instance(ContainerInterface::class, $container);
    $container->instance(EventDispatcherInterface::class, new FakeEventDispatcher());
    $container->instance(LoggerInterface::class, new FakeLogger());
    $container->instance(ClockInterface::class, new FakeClock('2026-12-18 12:00:00'));
    $container->bind(UuidGeneratorInterface::class, RandomUuidGenerator::class);
    $container->instance(ConfigRepositoryInterface::class, new FakeConfigRepository([
        'encryption.key' => 'queue-status-integration-key',
        'encryption.previous_keys' => [],
        'encryption.cipher' => 'aes-256-gcm',
        'encryption.aad_fallback' => true,
        'queue.queue' => 'default',
        'queue.retry_after' => 90,
        'queue.timeout' => 0,
        'queue.max_attempts' => 3,
        'queue.restart_signal_driver' => 'file',
        'queue.restart_signal' => sys_get_temp_dir() . '/queue-status-restart',
    ]));

    $parser = new ManifestParser();
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository([
        ...array_map(fn (string $package) => $parser->parse("$packages/$package"), $packageNames),
    ]));

    foreach ($packageNames as $package) {
        $module = require "$packages/$package/module.php";

        foreach ($module['bindings'] as $interface => $implementation) {
            $container->bind($interface, $implementation);
        }
    }

    return $container;
}

function queueStatusOutput(
    Container $container,
): string {
    $stream = fopen('php://memory', 'r+');
    $container->get(StatusCommand::class)->execute(new Input(['marko', 'queue:status']), new Output($stream));
    rewind($stream);

    return (string) stream_get_contents($stream);
}

describe('queue:status with a real container', function (): void {
    it('names the bound queue driver', function (): void {
        expect(queueStatusOutput(queueStatusContainer()))
            ->toContain('Queue Driver: marko/queue-sync (Marko\Queue\Sync\SyncQueue)');
    });

    it('names the real driver when a plugin intercepts the queue', function (): void {
        $container = queueStatusContainer(withPlugin: true);

        expect($container->get(QueueInterface::class))->toBeInstanceOf(PluginInterceptedInterface::class)
            ->and(queueStatusOutput($container))
            ->toContain('Queue Driver: marko/queue-sync (Marko\Queue\Sync\SyncQueue)');
    });

    it('names the class a closure binding returns', function (): void {
        $container = queueStatusContainer();
        $container->bind(
            QueueInterface::class,
            fn (ContainerInterface $container): QueueInterface => $container->get(SyncQueue::class),
        );

        expect(queueStatusOutput($container))
            ->toContain('Queue Driver: marko/queue-sync (Marko\Queue\Sync\SyncQueue)');
    });

    it('throws NoDriverException for queue:status when no queue driver is bound', function (): void {
        $container = queueStatusContainer(packageNames: ['queue']);

        expect(fn () => $container->get(StatusCommand::class))->toThrow(NoDriverException::class);
    });
});
