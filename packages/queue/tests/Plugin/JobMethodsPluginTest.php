<?php

declare(strict_types=1);

use Marko\Cache\Contracts\LockFactoryInterface;
use Marko\Cache\Lock\LockFactory;
use Marko\Cache\Memory\Lock\ArrayLockStore;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Plugin\InterceptorClassGenerator;
use Marko\Core\Plugin\PluginDiscovery;
use Marko\Core\Plugin\PluginInterceptor;
use Marko\Core\Plugin\PluginRegistry;
use Marko\Core\Sleep\UsleepSleeper;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\FailableJobInterface;
use Marko\Queue\Job;
use Marko\Queue\Plugin\JobMethodsPlugin;
use Marko\Queue\Plugin\UniqueJobPushPlugin;
use Marko\Queue\QueueInterface;
use Marko\Queue\Tests\Fixtures\InMemoryQueue;
use Marko\Queue\UniqueJobInterface;
use Marko\Queue\UniqueJobLocks;
use Marko\Queue\UniqueUntil;
use Marko\Testing\Fake\FakeClock;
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
 * A QueueInterface resolved from a container with the given plugins registered, as an app resolves it. The
 * driver is InMemoryQueue, which has no checks of its own, so only the plugins can refuse a job.
 *
 * @param list<class-string> $plugins
 */
function createJobMethodsInterceptedQueue(
    Container $container,
    array $plugins = [JobMethodsPlugin::class],
): QueueInterface {
    $registry = new PluginRegistry();

    foreach ($plugins as $plugin) {
        $registry->register(new PluginDiscovery()->parsePluginClass($plugin));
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
        $clock = new FakeClock();
        $container = new Container();
        $container->instance(ContainerInterface::class, $container);
        $container->instance(
            LockFactoryInterface::class,
            new LockFactory(new ArrayLockStore($clock), $clock, new UsleepSleeper()),
        );
        $queue = createJobMethodsInterceptedQueue(
            $container,
            [UniqueJobPushPlugin::class, JobMethodsPlugin::class],
        );
        $job = new JobMethodsPluginUniqueNoHandleJob();

        expect(fn () => $queue->push($job))->toThrow(QueueException::class);

        $lock = $container->get(LockFactoryInterface::class)
            ->create(new UniqueJobLocks($container)->lockName($job), Duration::fromSeconds(1));

        expect($lock->acquire())->toBeTrue();
    });
});
