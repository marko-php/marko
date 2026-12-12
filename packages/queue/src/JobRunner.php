<?php

declare(strict_types=1);

namespace Marko\Queue;

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Queue\Event\JobProcessedEvent;
use Marko\Queue\Event\JobProcessingEvent;
use ReflectionFunction;
use Throwable;

class JobRunner implements JobRunnerInterface
{
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * Any release request left on the job from an earlier attempt is cleared first, so release()
     * inside handle() is the only thing that sets releaseDelay for this attempt.
     *
     * handle() is called through the container, which resolves its parameters for this call only. A service that
     * cannot be built, or a job without a public handle(), is an exception of the attempt like any other.
     *
     * JobProcessingEvent is dispatched once the attempt is counted, just before handle(), and
     * JobProcessedEvent once handle() returns without throwing. Both carry the queue the job was taken from.
     *
     * @throws Throwable
     */
    public function run(
        JobInterface $job,
        string $queue,
    ): void {
        $job->clearRelease();
        $job->incrementAttempts();
        $this->eventDispatcher->dispatch(new JobProcessingEvent($job, $queue));

        try {
            $this->container->call(JobMethods::handle($job));
        } catch (Throwable $e) {
            $job->incrementExceptions();

            throw $e;
        }

        $this->eventDispatcher->dispatch(new JobProcessedEvent($job, $queue));
    }

    /**
     * The exception goes in by the name of failed()'s first parameter, so the hook can call it what it likes.
     * Every other parameter comes from the container.
     *
     * @throws Throwable
     */
    public function callFailed(
        FailableJobInterface&JobInterface $job,
        Throwable $exception,
    ): void {
        $failed = JobMethods::failed($job);
        $exceptionParameter = new ReflectionFunction($failed)->getParameters()[0]->getName();

        $this->container->call($failed, [$exceptionParameter => $exception]);
    }
}
