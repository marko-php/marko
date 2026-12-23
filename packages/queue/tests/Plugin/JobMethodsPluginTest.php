<?php

declare(strict_types=1);

use Marko\Cache\Contracts\LockFactoryInterface;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDiscovery;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\FailableJobInterface;
use Marko\Queue\Job;
use Marko\Queue\JobInterface;
use Marko\Queue\Plugin\JobMethodsPlugin;
use Marko\Queue\QueueInterface;
use Marko\Queue\Tests\Fixtures\InMemoryQueue;
use Marko\Queue\Tests\Fixtures\ShippedPluginOrder;
use Marko\Queue\UniqueJobInterface;
use Marko\Queue\UniqueJobLocks;
use Marko\Queue\UniqueUntil;
use Marko\Testing\Fake\FakeLockFactory;
use Time\Duration;

class JobMethodsPluginNoHandleJob extends Job {}

class JobMethodsPluginNarrowFailedJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(
        RuntimeException $exception,
    ): void {}
}

class JobMethodsPluginUniqueNoHandleJob extends Job implements UniqueJobInterface
{
    public function uniqueId(): string
    {
        return 'no-handle';
    }

    public function uniqueFor(): Duration
    {
        return Duration::fromSeconds(60);
    }

    public function uniqueUntil(): UniqueUntil
    {
        return UniqueUntil::Processed;
    }
}

/**
 * A plugin of a vendor module that loads before marko/queue: without a list it runs before every queue
 * plugin.
 */
#[Plugin(target: QueueInterface::class)]
class JobMethodsPluginEarlyVendorPlugin
{
    /** @var list<class-string<JobInterface>> */
    public array $seen = [];

    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before(method: 'push')]
    public function beforePush(
        JobInterface $job,
        ?string $queue = null,
    ): null {
        $this->seen[] = $job::class;

        return null;
    }

    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before(method: 'later')]
    public function beforeLater(
        Duration $delay,
        JobInterface $job,
        ?string $queue = null,
    ): null {
        $this->seen[] = $job::class;

        return null;
    }
}

/**
 * A QueueInterface resolved from a container with the given plugins, as an app resolves it. The driver is
 * InMemoryQueue, which has no checks of its own, so only the plugins can refuse a job.
 */
function createJobMethodsInterceptedQueue(
    Container $container,
    ?PluginRegistry $registry = null,
): QueueInterface {
    if ($registry === null) {
        $registry = new PluginRegistry();
        $registry->register(new PluginDiscovery()->parsePluginClass(JobMethodsPlugin::class));
    }

    $container->setPluginInterceptor(new PluginInterceptor($container, $registry, new InterceptorClassGenerator()));
    $container->bind(QueueInterface::class, InMemoryQueue::class);

    return $container->get(QueueInterface::class);
}

describe('JobMethodsPlugin', function (): void {
    it('throws when a job without handle() is pushed, and queues nothing', function (): void {
        $queue = createJobMethodsInterceptedQueue(new Container());

        expect(fn () => $queue->push(new JobMethodsPluginNoHandleJob()))->toThrow(QueueException::class)
            ->and($queue->size())->toBe(0);
    });

    it('throws when a job without handle() is pushed with a delay', function (): void {
        $queue = createJobMethodsInterceptedQueue(new Container());

        expect(fn () => $queue->later(Duration::fromSeconds(60), new JobMethodsPluginNoHandleJob()))
            ->toThrow(QueueException::class)
            ->and($queue->size())->toBe(0);
    });

    it('throws when a failed() method of a pushed job does not take the Throwable first', function (): void {
        $queue = createJobMethodsInterceptedQueue(new Container());

        expect(fn () => $queue->push(new JobMethodsPluginNarrowFailedJob()))->toThrow(QueueException::class)
            ->and($queue->size())->toBe(0);
    });

    it('runs before the unique-job lock is taken', function (): void {
        $container = new Container();
        $container->instance(ContainerInterface::class, $container);
        $container->instance(
            LockFactoryInterface::class,
            new FakeLockFactory(),
        );
        $earlyPlugin = new JobMethodsPluginEarlyVendorPlugin();
        $container->instance(JobMethodsPluginEarlyVendorPlugin::class, $earlyPlugin);
        $queue = createJobMethodsInterceptedQueue(
            $container,
            ShippedPluginOrder::registry(earlyVendorPlugins: [JobMethodsPluginEarlyVendorPlugin::class]),
        );
        $job = new JobMethodsPluginUniqueNoHandleJob();

        expect(fn () => $queue->push($job))->toThrow(QueueException::class)
            ->and(fn () => $queue->later(Duration::fromSeconds(60), $job))->toThrow(QueueException::class)
            ->and($earlyPlugin->seen)->toBeEmpty();

        $lock = $container->get(LockFactoryInterface::class)
            ->create(new UniqueJobLocks($container)->lockName($job), Duration::fromSeconds(1));

        expect($lock->acquire())->toBeTrue();
    });
});
