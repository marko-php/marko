<?php

declare(strict_types=1);

use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\FailableJobInterface;
use Marko\Queue\Job;
use Marko\Queue\JobMethods;

class JobMethodsNoHandleJob extends Job {}

class JobMethodsCallOnlyJob extends Job
{
    public function __call(
        string $name,
        array $arguments,
    ): void {}
}

class JobMethodsProtectedHandleJob extends Job
{
    protected function handle(): void {}
}

class JobMethodsNotFailableJob extends Job
{
    public function handle(): void {}

    public function failed(): void {}
}

class JobMethodsFailedTakesThrowableJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(Throwable $exception): void {}
}

class JobMethodsFailedTakesNullableJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(?Throwable $exception): void {}
}

class JobMethodsFailedTakesMixedJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(mixed $exception): void {}
}

class JobMethodsFailedTakesUntypedJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed($exception): void {}
}

class JobMethodsFailedTakesObjectJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(object $exception): void {}
}

class JobMethodsFailedTakesStringableJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(Stringable $exception): void {}
}

class JobMethodsFailedTakesUnionJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(Throwable|string $exception): void {}
}

class JobMethodsFailableWithoutFailedJob extends Job implements FailableJobInterface
{
    public function handle(): void {}
}

class JobMethodsProtectedFailedJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    protected function failed(Throwable $exception): void {}
}

class JobMethodsService {}

class JobMethodsFailedRefusesNoneJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(): void {}
}

class JobMethodsFailedRefusesServiceJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(JobMethodsService $service): void {}
}

class JobMethodsFailedRefusesNarrowJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(RuntimeException $exception): void {}
}

class JobMethodsFailedRefusesStringJob extends Job implements FailableJobInterface
{
    public function handle(): void {}

    public function failed(string $message): void {}
}

describe('JobMethods', function (): void {
    it('refuses a job without a handle() method and names the job', function (): void {
        foreach ([new JobMethodsNoHandleJob(), new JobMethodsCallOnlyJob()] as $job) {
            $exception = null;

            try {
                JobMethods::handle($job);
            } catch (QueueException $e) {
                $exception = $e;
            }

            expect($exception)->toBeInstanceOf(QueueException::class)
                ->and($exception->getMessage())
                ->toContain($job::class)
                ->toContain('handle()')
                ->and($exception->getContext())->toContain('no handle() method')
                ->and($exception->getSuggestion())->toContain('public function handle(');
        }
    });

    it('refuses a job whose handle() method is not public', function (): void {
        $exception = null;

        try {
            JobMethods::handle(new JobMethodsProtectedHandleJob());
        } catch (QueueException $e) {
            $exception = $e;
        }

        expect($exception)->toBeInstanceOf(QueueException::class)
            ->and($exception->getMessage())->toContain(JobMethodsProtectedHandleJob::class)
            ->and($exception->getContext())->toContain('not public');
    });

    it('does not check failed() on a job that is not failable', function (): void {
        expect(fn () => JobMethods::validate(new JobMethodsNotFailableJob()))->not->toThrow(Throwable::class);
    });

    it('refuses a failable job without a failed() method', function (): void {
        foreach ([JobMethodsFailableWithoutFailedJob::class, JobMethodsProtectedFailedJob::class] as $jobClass) {
            $job = new $jobClass();
            $exception = null;

            try {
                JobMethods::validate($job);
            } catch (QueueException $e) {
                $exception = $e;
            }

            expect($exception)->toBeInstanceOf(QueueException::class)
                ->and($exception->getMessage())
                ->toContain($jobClass)
                ->toContain('failed()')
                ->and($exception->getSuggestion())->toContain('public function failed(Throwable $exception');
        }
    });

    it(
        'refuses a failed() method whose first parameter is not a Throwable',
        function (string $jobClass, string $reason): void {
            $exception = null;

            try {
                JobMethods::validate(new $jobClass());
            } catch (QueueException $e) {
                $exception = $e;
            }

            expect($exception)->toBeInstanceOf(QueueException::class)
                ->and($exception->getMessage())->toContain($jobClass)
                ->and($exception->getContext())->toContain($reason)
                ->and($exception->getSuggestion())->toContain('failed(Throwable $exception');
        },
    )->with([
        'no parameters' => [JobMethodsFailedRefusesNoneJob::class, 'takes no parameters'],
        'a service first' => [JobMethodsFailedRefusesServiceJob::class, 'JobMethodsService $service'],
        'RuntimeException' => [JobMethodsFailedRefusesNarrowJob::class, 'RuntimeException $exception'],
        'string' => [JobMethodsFailedRefusesStringJob::class, 'string $message'],
    ]);

    it('accepts a failed() method whose first parameter takes every Throwable', function (string $jobClass): void {
        $job = new $jobClass();

        JobMethods::validate($job);

        expect(JobMethods::failed($job))->toBeInstanceOf(Closure::class);
    })->with([
        'Throwable' => [JobMethodsFailedTakesThrowableJob::class],
        '?Throwable' => [JobMethodsFailedTakesNullableJob::class],
        'mixed' => [JobMethodsFailedTakesMixedJob::class],
        'no type' => [JobMethodsFailedTakesUntypedJob::class],
        'object' => [JobMethodsFailedTakesObjectJob::class],
        'Stringable' => [JobMethodsFailedTakesStringableJob::class],
        'Throwable|string' => [JobMethodsFailedTakesUnionJob::class],
    ]);
});
