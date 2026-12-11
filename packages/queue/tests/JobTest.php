<?php

declare(strict_types=1);

use Marko\Queue\Job;
use Marko\Queue\JobInterface;

class TestJob extends Job
{
    public function __construct(
        public string $message = 'test',
    ) {}

    public function handle(): void
    {
        // Test implementation
    }
}

class CustomMaxAttemptsJob extends Job
{
    #[Override]
    public protected(set) ?int $maxAttempts = 10;

    public function handle(): void
    {
        // Job with custom max attempts for serialization testing
    }
}

class FixedBackoffJob extends Job
{
    #[Override]
    public protected(set) array|int|null $backoff = 5;

    public function handle(): void {}
}

class ListBackoffJob extends Job
{
    #[Override]
    public protected(set) array|int|null $backoff = [5, 30, 120];

    public function handle(): void {}
}

describe('Job', function (): void {
    it('defaults backoff to null so the queue.backoff config applies', function (): void {
        expect((new TestJob())->backoff)->toBeNull();
    });

    it('lets a job subclass declare an int or list backoff', function (): void {
        expect((new FixedBackoffJob())->backoff)->toBe(5)
            ->and((new ListBackoffJob())->backoff)->toBe([5, 30, 120]);
    });

    it('implements JobInterface', function (): void {
        $reflection = new ReflectionClass(Job::class);

        expect($reflection->isAbstract())->toBeTrue()
            ->and($reflection->implementsInterface(JobInterface::class))->toBeTrue();
    });

    it('serialize and unserialize work correctly', function (): void {
        $job = new TestJob('hello world');
        $job->setId('job-123');
        $job->incrementAttempts();

        $serialized = $job->serialize();

        expect($serialized)->toBeString();

        $unserialized = TestJob::unserialize($serialized);

        expect($unserialized)->toBeInstanceOf(TestJob::class)
            ->and($unserialized->message)->toBe('hello world')
            ->and($unserialized->id)->toBe('job-123')
            ->and($unserialized->attempts)->toBe(1);
    });

    it('tracks attempts correctly', function (): void {
        $job = new TestJob();

        expect($job->attempts)->toBe(0);

        $job->incrementAttempts();

        expect($job->attempts)->toBe(1);

        $job->incrementAttempts();
        $job->incrementAttempts();

        expect($job->attempts)->toBe(3);
    });

    it('defaults Job maxAttempts to null so the config default applies', function (): void {
        $job = new TestJob();

        expect($job->maxAttempts)->toBeNull();
    });

    it('returns null id by default', function (): void {
        $job = new TestJob();

        expect($job->id)->toBeNull();
    });

    it('allows setting and getting id', function (): void {
        $job = new TestJob();
        $job->setId('my-job-id');

        expect($job->id)->toBe('my-job-id');
    });

    it('Job handles custom maxAttempts', function (): void {
        $customJob = new class () extends Job
        {
            public protected(set) ?int $maxAttempts = 5;

            public function handle(): void
            {
                // Custom job with different max attempts
            }
        };

        expect($customJob->maxAttempts)->toBe(5);

        // Test another custom value
        $singleAttemptJob = new class () extends Job
        {
            public protected(set) ?int $maxAttempts = 1;

            public function handle(): void {}
        };

        expect($singleAttemptJob->maxAttempts)->toBe(1);

        // Test that custom maxAttempts persists through serialization using named class
        $customAttemptsJob = new CustomMaxAttemptsJob();
        $customAttemptsJob->setId('custom-job-1');
        $serialized = $customAttemptsJob->serialize();
        $unserialized = CustomMaxAttemptsJob::unserialize($serialized);

        expect($unserialized->maxAttempts)->toBe(10);
    });
});
