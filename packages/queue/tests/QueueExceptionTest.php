<?php

declare(strict_types=1);

use Marko\Queue\Exceptions\JobFailedException;
use Marko\Queue\Exceptions\JobTimedOutException;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\Exceptions\SerializationException;
use Time\Duration;

describe('QueueException', function (): void {
    it('QueueException::noDriverInstalled() method is removed', function (): void {
        expect(method_exists(QueueException::class, 'noDriverInstalled'))->toBeFalse();
    });

    it('has configFileNotFound factory method', function (): void {
        $exception = QueueException::configFileNotFound('/path/to/config/queue.php');

        expect($exception)->toBeInstanceOf(QueueException::class)
            ->and($exception->getMessage())->toContain('queue.php')
            ->and($exception->getContext())->toContain('/path/to/config/queue.php')
            ->and($exception->getSuggestion())->toContain('config');
    });

    it('names both spans in seconds when the worker timeout is not below retry_after', function (): void {
        $exception = QueueException::timeoutNotBelowRetryAfter(
            timeout: Duration::fromSeconds(90),
            retryAfter: Duration::fromSeconds(60),
            queue: 'mail',
            retryAfterKey: 'queue.queues.mail.retry_after',
        );

        expect($exception->getMessage())->toBe(
            'The queue worker timeout (90 seconds) must be shorter than queue.queues.mail.retry_after (60 seconds)'
            . " on queue 'mail'.",
        );
    });
});

describe('JobFailedException', function (): void {
    it('has fromException factory method', function (): void {
        $originalException = new RuntimeException('Database connection lost');
        $exception = JobFailedException::fromException(jobClass: 'App\Jobs\SendEmail', exception: $originalException);

        expect($exception)->toBeInstanceOf(JobFailedException::class)
            ->and($exception)->toBeInstanceOf(QueueException::class)
            ->and($exception->getPrevious())->toBe($originalException);
    });

    it('includes job class name in message', function (): void {
        $originalException = new RuntimeException('Something went wrong');
        $exception = JobFailedException::fromException(
            jobClass: 'App\Jobs\ProcessPayment',
            exception: $originalException,
        );

        expect($exception->getMessage())->toContain('App\Jobs\ProcessPayment');
    });
});

describe('SerializationException', function (): void {
    it('has invalidJobData factory method', function (): void {
        $exception = SerializationException::invalidJobData('corrupted payload');

        expect($exception)->toBeInstanceOf(SerializationException::class)
            ->and($exception)->toBeInstanceOf(QueueException::class)
            ->and($exception->getMessage())->toContain('Invalid job data')
            ->and($exception->getContext())->toContain('corrupted payload')
            ->and($exception->getSuggestion())->not->toBeEmpty();
    });

    it('has unserializableClosure factory method', function (): void {
        $exception = SerializationException::unserializableClosure('App\Jobs\SendEmail');

        expect($exception)->toBeInstanceOf(SerializationException::class)
            ->and($exception->getMessage())->toContain('closure')
            ->and($exception->getContext())->toContain('App\Jobs\SendEmail')
            ->and($exception->getSuggestion())->toContain('Closure');
    });
});

it('Exception factories include proper context', function (): void {
    $queueConfigNotFound = QueueException::configFileNotFound('/config/queue.php');
    expect($queueConfigNotFound->getMessage())->not->toBeEmpty()
        ->and($queueConfigNotFound->getContext())->toContain('/config/queue.php')
        ->and($queueConfigNotFound->getSuggestion())->not->toBeEmpty();

    $jobFailed = JobFailedException::fromException(
        jobClass: 'App\Jobs\TestJob',
        exception: new RuntimeException('Test error'),
    );
    expect($jobFailed->getMessage())->toContain('App\Jobs\TestJob')
        ->and($jobFailed->getMessage())->toContain('Test error')
        ->and($jobFailed->getContext())->toContain('App\Jobs\TestJob')
        ->and($jobFailed->getSuggestion())->not->toBeEmpty()
        ->and($jobFailed->getPrevious())->toBeInstanceOf(RuntimeException::class);

    $serializationInvalid = SerializationException::invalidJobData('missing class');
    expect($serializationInvalid->getMessage())->not->toBeEmpty()
        ->and($serializationInvalid->getContext())->toContain('missing class')
        ->and($serializationInvalid->getSuggestion())->not->toBeEmpty();

    $serializationClosure = SerializationException::unserializableClosure('App\Jobs\ClosureJob');
    expect($serializationClosure->getMessage())->not->toBeEmpty()
        ->and($serializationClosure->getContext())->toContain('App\Jobs\ClosureJob')
        ->and($serializationClosure->getSuggestion())->not->toBeEmpty();
});

describe('JobTimedOutException', function (): void {
    it("suggests raising the job's own \$timeout as well as the worker timeout", function (): void {
        $exception = JobTimedOutException::exceeded(jobClass: 'App\Jobs\RenderVideo', seconds: 30);

        expect($exception->getMessage())->toBe("Job 'App\Jobs\RenderVideo' exceeded the 30-second timeout.")
            ->and($exception->getSuggestion())->toContain("the job's \$timeout property")
            ->and($exception->getSuggestion())->toContain('queue.timeout / --timeout')
            ->and($exception->getSuggestion())->toContain('below queue.retry_after');
    });
});
