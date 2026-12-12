<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Event\Event;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Exceptions\BindingException;
use Marko\Queue\Event\JobProcessedEvent;
use Marko\Queue\Event\JobProcessingEvent;
use Marko\Queue\FailableJobInterface;
use Marko\Queue\Job;
use Marko\Queue\JobRunner;
use Marko\Queue\JobRunnerInterface;
use Marko\Testing\Fake\FakeEventDispatcher;
use Time\Duration;

class JobRunnerPlainJob extends Job
{
    public int $handled = 0;

    public ?int $attemptsWhenHandled = null;

    public ?int $releaseDelayWhenHandled = null;

    public function __construct(
        public readonly bool $fails = false,
        public readonly ?int $releaseWith = null,
    ) {}

    public function handle(): void
    {
        $this->handled++;
        $this->attemptsWhenHandled = $this->attempts;
        $this->releaseDelayWhenHandled = $this->releaseDelay;

        if ($this->releaseWith !== null) {
            $this->release(Duration::fromSeconds($this->releaseWith));
        }

        if ($this->fails) {
            throw new RuntimeException('plain job failed');
        }
    }
}

class JobRunnerRecorder
{
    /** @var list<string> */
    public array $handled = [];
}

interface JobRunnerUnboundService {}

class JobRunnerServiceJob extends Job
{
    public function __construct(
        public readonly string $data,
    ) {}

    public function handle(
        JobRunnerRecorder $recorder,
    ): void {
        $recorder->handled[] = $this->data;
    }
}

class JobRunnerBuiltinParameterJob extends Job
{
    public function handle(
        string $name,
    ): void {}
}

class JobRunnerUnboundServiceJob extends Job
{
    public function handle(
        JobRunnerUnboundService $service,
    ): void {}
}

class JobRunnerFailedServiceJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(
        Throwable $exception,
        JobRunnerRecorder $recorder,
    ): void {
        $recorder->handled[] = $exception->getMessage();
    }
}

class JobRunnerFailedShortNameJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(
        Throwable $e,
        JobRunnerRecorder $recorder,
    ): void {
        $recorder->handled[] = 'e:' . $e->getMessage();
    }
}

class JobRunnerFailedUntypedJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(
        $reason,
        JobRunnerRecorder $recorder,
    ): void {
        $recorder->handled[] = 'reason:' . $reason->getMessage();
    }
}

describe('JobRunner', function (): void {
    it('implements JobRunnerInterface', function (): void {
        expect(new JobRunner(new Container(), new FakeEventDispatcher()))
            ->toBeInstanceOf(JobRunnerInterface::class);
    });

    it('has no withContainer() method', function (): void {
        expect(method_exists(JobRunnerInterface::class, 'withContainer'))->toBeFalse()
            ->and(method_exists(JobRunner::class, 'withContainer'))->toBeFalse();
    });

    it('needs only a container and an event dispatcher', function (): void {
        $job = new JobRunnerPlainJob();

        new JobRunner(new Container(), new FakeEventDispatcher())->run($job, 'default');

        expect($job->handled)->toBe(1)
            ->and(array_map(
                fn (ReflectionParameter $parameter): string => $parameter->getName(),
                new ReflectionMethod(JobRunner::class, '__construct')->getParameters(),
            ))->toBe(['container', 'eventDispatcher']);
    });

    it('increments attempts before handling the job', function (): void {
        $job = new JobRunnerPlainJob();

        new JobRunner(new Container(), new FakeEventDispatcher())->run($job, 'default');

        expect($job->handled)->toBe(1)
            ->and($job->attemptsWhenHandled)->toBe(1)
            ->and($job->attempts)->toBe(1)
            ->and($job->exceptions)->toBe(0);
    });

    it('counts an exception and rethrows it when handle() throws', function (): void {
        $job = new JobRunnerPlainJob(fails: true);
        $runner = new JobRunner(new Container(), new FakeEventDispatcher());

        expect(fn () => $runner->run($job, 'default'))->toThrow(RuntimeException::class, 'plain job failed')
            ->and($job->exceptions)->toBe(1)
            ->and($job->attempts)->toBe(1);
    });

    it('does not count a release requested from inside handle() as an exception', function (): void {
        $job = new JobRunnerPlainJob(releaseWith: 30);

        new JobRunner(new Container(), new FakeEventDispatcher())->run($job, 'default');

        expect($job->releaseDelay)->toBe(30)
            ->and($job->exceptions)->toBe(0);
    });

    it('clears a release request left over from an earlier attempt before handling the job', function (): void {
        $job = new JobRunnerPlainJob();
        $job->release(Duration::fromSeconds(30));

        new JobRunner(new Container(), new FakeEventDispatcher())->run($job, 'default');

        expect($job->releaseDelayWhenHandled)->toBeNull()
            ->and($job->releaseDelay)->toBeNull();
    });

    it('dispatches JobProcessingEvent before handle() and JobProcessedEvent after it returns', function (): void {
        $events = new class () implements EventDispatcherInterface
        {
            /** @var list<string> */
            public array $log = [];

            public function dispatch(
                Event $event,
            ): void {
                $this->log[] = $event::class . ':' . $event->jobId . ':attempt ' . $event->job->attempts;
            }
        };
        $job = new JobRunnerPlainJob();
        $job->setId('job-7');

        new JobRunner(new Container(), $events)->run($job, 'default');

        expect($events->log)->toBe([
            JobProcessingEvent::class . ':job-7:attempt 1',
            JobProcessedEvent::class . ':job-7:attempt 1',
        ])->and($job->handled)->toBe(1);
    });

    it('dispatches JobProcessingEvent before handle() runs', function (): void {
        $events = new FakeEventDispatcher();
        $job = new class ($events) extends Job
        {
            public int $processingEventsSeen = -1;

            public function __construct(
                private readonly FakeEventDispatcher $events,
            ) {}

            public function handle(): void
            {
                $this->processingEventsSeen = count($this->events->dispatched(JobProcessingEvent::class));
            }
        };

        new JobRunner(new Container(), $events)->run($job, 'default');

        expect($job->processingEventsSeen)->toBe(1)
            ->and($events->dispatched(JobProcessingEvent::class)[0]->job)->toBe($job)
            ->and($events->dispatched(JobProcessingEvent::class)[0]->jobClass)->toBe($job::class);
    });

    it('passes the queue it is given to JobProcessingEvent and JobProcessedEvent', function (): void {
        $events = new FakeEventDispatcher();

        new JobRunner(new Container(), $events)->run(new JobRunnerPlainJob(), 'engine');

        expect($events->dispatched(JobProcessingEvent::class)[0]->queue)->toBe('engine')
            ->and($events->dispatched(JobProcessedEvent::class)[0]->queue)->toBe('engine');
    });

    it('does not dispatch JobProcessedEvent when handle() throws', function (): void {
        $events = new FakeEventDispatcher();
        $runner = new JobRunner(new Container(), $events);

        expect(fn () => $runner->run(new JobRunnerPlainJob(fails: true), 'default'))->toThrow(RuntimeException::class);

        expect($events->dispatched(JobProcessingEvent::class))->toHaveCount(1)
            ->and($events->dispatched(JobProcessedEvent::class))->toBe([]);
    });

    it('gives handle() the services it type-hints', function (): void {
        $recorder = new JobRunnerRecorder();
        $container = new Container();
        $container->instance(JobRunnerRecorder::class, $recorder);

        new JobRunner($container, new FakeEventDispatcher())
            ->run(new JobRunnerServiceJob('order-17'), 'default');

        expect($recorder->handled)->toBe(['order-17']);
    });

    it('holds no service and no container in the serialized job after a run', function (): void {
        $container = new Container();
        $container->instance(JobRunnerRecorder::class, new JobRunnerRecorder());
        $job = new JobRunnerServiceJob('order-17');
        $propertiesBefore = array_keys(get_object_vars($job));

        new JobRunner($container, new FakeEventDispatcher())->run($job, 'default');

        expect(array_keys(get_object_vars($job)))->toBe($propertiesBefore)
            ->and($job->serialize())
            ->not->toContain(JobRunnerRecorder::class)
            ->not->toContain(Container::class);
    });

    it(
        'throws an exception naming the job and the parameter for a builtin handle() parameter without a default',
        function (): void {
            $runner = new JobRunner(new Container(), new FakeEventDispatcher());
            $exception = null;

            try {
                $runner->run(new JobRunnerBuiltinParameterJob(), 'default');
            } catch (BindingException $e) {
                $exception = $e;
            }

            expect($exception)->toBeInstanceOf(BindingException::class)
                ->and($exception->getMessage())
                ->toContain(JobRunnerBuiltinParameterJob::class)
                ->toContain('$name');
        },
    );

    it('counts an exception when a service of handle() cannot be resolved', function (): void {
        $job = new JobRunnerUnboundServiceJob();
        $runner = new JobRunner(new Container(), new FakeEventDispatcher());

        expect(fn () => $runner->run($job, 'default'))->toThrow(BindingException::class)
            ->and($job->exceptions)->toBe(1)
            ->and($job->attempts)->toBe(1);
    });

    it('gives failed() the Throwable and the services it type-hints', function (): void {
        $recorder = new JobRunnerRecorder();
        $container = new Container();
        $container->instance(JobRunnerRecorder::class, $recorder);

        new JobRunner($container, new FakeEventDispatcher())
            ->callFailed(new JobRunnerFailedServiceJob(), new RuntimeException('smtp down'));

        expect($recorder->handled)->toBe(['smtp down']);
    });

    it('passes the Throwable to failed() whatever its parameter is called', function (): void {
        $recorder = new JobRunnerRecorder();
        $container = new Container();
        $container->instance(JobRunnerRecorder::class, $recorder);
        $runner = new JobRunner($container, new FakeEventDispatcher());

        $runner->callFailed(new JobRunnerFailedShortNameJob(), new RuntimeException('first'));
        $runner->callFailed(new JobRunnerFailedUntypedJob(), new RuntimeException('second'));

        expect($recorder->handled)->toBe(['e:first', 'reason:second']);
    });
});
