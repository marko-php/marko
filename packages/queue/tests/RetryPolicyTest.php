<?php

declare(strict_types=1);

use Marko\Queue\Exceptions\JobAttemptsExhaustedException;
use Marko\Queue\Exceptions\JobExceptionsExhaustedException;
use Marko\Queue\Exceptions\JobRetryDeadlinePassedException;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\Job;
use Marko\Queue\QueueConfig;
use Marko\Queue\RetryDecision;
use Marko\Queue\RetryPolicy;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

class RetryPolicyTestJob extends Job
{
    /**
     * @param int|list<int>|null $backoff
     */
    public function __construct(
        ?int $maxAttempts = null,
        ?int $maxExceptions = null,
        array|int|null $backoff = null,
    ) {
        $this->maxAttempts = $maxAttempts;
        $this->maxExceptions = $maxExceptions;
        $this->backoff = $backoff;
    }

    public function handle(): void {}
}

/**
 * A job whose stored releaseDelay is $delay, as an old or hand-edited payload would hold it.
 */
function storedReleaseDelayJob(
    int $delay,
): Job {
    $job = new RetryPolicyTestJob();
    new ReflectionProperty(Job::class, 'releaseDelay')->setValue($job, $delay);

    return $job;
}

/**
 * @param array<string, mixed> $values
 */
function createRetryPolicy(
    FakeClock $clock = new FakeClock('2026-10-31 12:00:00'),
    array $values = [],
): RetryPolicy {
    return new RetryPolicy(
        new QueueConfig(new FakeConfigRepository(array_merge(['queue.max_attempts' => 3], $values))),
        $clock,
    );
}

/**
 * Run the given number of attempts on the job, each ending in an exception when $failing is true.
 */
function attemptRetryPolicyJob(
    Job $job,
    int $attempts,
    bool $failing = false,
): Job {
    for ($i = 0; $i < $attempts; $i++) {
        $job->incrementAttempts();

        if ($failing) {
            $job->incrementExceptions();
        }
    }

    return $job;
}

describe('RetryPolicy', function (): void {
    it('releases a failed job after the job\'s own backoff as a Duration', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: 15), 1, failing: true);

        $decision = createRetryPolicy()->decide($job, new RuntimeException('boom'));

        expect($decision->delay)->toEqual(Duration::fromSeconds(15));
    });

    it(
        'picks the backoff for the attempt from a job\'s list and repeats the last one, as a Duration',
        function (): void {
            $policy = createRetryPolicy();
            $backoffs = array_map(
                fn (int $attempts): Duration => $policy->backoffFor(
                    attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: [5, 30, 120]), $attempts),
                ),
                [1, 2, 3, 4, 7],
            );

            expect($backoffs)->toEqual(array_map(Duration::fromSeconds(...), [5, 30, 120, 120, 120]));
        },
    );

    it('backs off by the queue.backoff seconds as a Duration when the job sets none', function (): void {
        $fixed = createRetryPolicy(values: ['queue.backoff' => 15]);
        $list = createRetryPolicy(values: ['queue.backoff' => [10, 60]]);

        expect($fixed->backoffFor(attemptRetryPolicyJob(new RetryPolicyTestJob(), 2)))
            ->toEqual(Duration::fromSeconds(15))
            ->and($list->backoffFor(attemptRetryPolicyJob(new RetryPolicyTestJob(), 1)))
            ->toEqual(Duration::fromSeconds(10))
            ->and($list->backoffFor(attemptRetryPolicyJob(new RetryPolicyTestJob(), 3)))
            ->toEqual(Duration::fromSeconds(60));
    });

    it('backs off exponentially as a Duration when no backoff is set', function (): void {
        $policy = createRetryPolicy();
        $backoffs = array_map(
            fn (int $attempts): Duration => $policy->backoffFor(
                attemptRetryPolicyJob(new RetryPolicyTestJob(), $attempts),
            ),
            [1, 2, 3, 6],
        );

        expect($backoffs)->toEqual(array_map(Duration::fromSeconds(...), [20, 40, 80, 640]));
    });

    it('caps the built-in backoff at 24 hours', function (int $attempts, int $seconds): void {
        $job = new RetryPolicyTestJob();
        new ReflectionProperty(Job::class, 'attempts')->setValue($job, $attempts);

        expect(createRetryPolicy()->backoffFor($job))->toEqual(Duration::fromSeconds($seconds));
    })->with([
        'attempt 13 stays under the cap' => [13, 81920],
        'attempt 14 reaches the cap' => [14, 86400],
        'attempt 25' => [25, 86400],
        'PHP_INT_MAX attempts' => [PHP_INT_MAX, 86400],
    ]);

    it('does not cap a configured backoff above 24 hours', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: [172800]), 1);

        expect(createRetryPolicy(values: ['queue.backoff' => 259200])->backoffFor(
            attemptRetryPolicyJob(new RetryPolicyTestJob(), 1),
        ))->toEqual(Duration::fromSeconds(259200))
            ->and(createRetryPolicy()->backoffFor($job))->toEqual(Duration::fromSeconds(172800));
    });

    it('stops growing the exponential backoff instead of overflowing for a job with many attempts', function (): void {
        $policy = createRetryPolicy();
        $backoffs = array_map(
            fn (int $attempts): Duration => $policy->backoffFor(
                attemptRetryPolicyJob(new RetryPolicyTestJob(), $attempts),
            ),
            [24, 25, 64, 5000],
        );

        expect($backoffs)->toEqual(array_fill(0, 4, Duration::fromSeconds(86400)));
    });

    it(
        'fails the job with an invalid backoff error when its backoff is beyond the representable range',
        function (): void {
            $job = attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: PHP_INT_MAX), 1, failing: true);
            $configJob = attemptRetryPolicyJob(new RetryPolicyTestJob(), 1, failing: true);

            $decision = createRetryPolicy()->decide($job, new RuntimeException('boom'));
            $configDecision = createRetryPolicy(values: ['queue.backoff' => [PHP_INT_MAX]])
                ->decide($configJob, new RuntimeException('boom'));

            expect($decision->shouldRelease())->toBeFalse()
                ->and($decision->failure)->toBeInstanceOf(QueueException::class)
                ->and($decision->failure?->getMessage())->toContain('Invalid queue backoff in job ')
                ->and($configDecision->failure)->toBeInstanceOf(QueueException::class)
                ->and($configDecision->failure?->getMessage())->toContain(
                    'Invalid queue backoff in config queue.backoff',
                );
        },
    );

    it(
        'fails the job with a QueueException when its stored release delay is out of range',
        function (int $delay): void {
            $job = attemptRetryPolicyJob(storedReleaseDelayJob($delay), 1);

            $decision = createRetryPolicy()->decide($job);

            expect($decision->shouldRelease())->toBeFalse()
                ->and($decision->failure)->toBeInstanceOf(QueueException::class)
                ->and($decision->failure?->getMessage())->toContain('Invalid release delay');
        },
    )->with([
        'beyond the range' => [PHP_INT_MAX],
        'negative' => [-1],
    ]);

    it('releases a job with attempts left after its backoff', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: 15), 1, failing: true);

        $decision = createRetryPolicy()->decide($job, new RuntimeException('boom'));

        expect($decision)->toBeInstanceOf(RetryDecision::class)
            ->and($decision->shouldRelease())->toBeTrue()
            ->and($decision->delay)->toEqual(Duration::fromSeconds(15))
            ->and($decision->failure)->toBeNull();
    });

    it('releases a self-released job after the delay it asked for, not its backoff', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: 15), 1);
        $job->release(Duration::fromSeconds(42));

        $decision = createRetryPolicy()->decide($job);

        expect($decision->shouldRelease())->toBeTrue()
            ->and($decision->delay)->toEqual(Duration::fromSeconds(42));
    });

    it('fails a job once its attempts reach maxAttempts', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(maxAttempts: 2), 2, failing: true);

        $decision = createRetryPolicy()->decide($job, new RuntimeException('boom'));

        expect($decision->shouldRelease())->toBeFalse()
            ->and($decision->delay)->toBeNull()
            ->and($decision->failure)->toBeInstanceOf(JobAttemptsExhaustedException::class)
            ->and($decision->failure?->getMessage())->toContain('2 of its 2 attempts');
    });

    it('uses the queue.max_attempts config when the job has no maxAttempts', function (): void {
        $policy = createRetryPolicy(values: ['queue.max_attempts' => 4]);

        expect($policy->maxAttemptsFor(new RetryPolicyTestJob()))->toBe(4)
            ->and($policy->maxAttemptsFor(new RetryPolicyTestJob(maxAttempts: 7)))->toBe(7)
            ->and($policy->decide(attemptRetryPolicyJob(new RetryPolicyTestJob(), 3))->shouldRelease())->toBeTrue()
            ->and($policy->decide(attemptRetryPolicyJob(new RetryPolicyTestJob(), 4))->shouldRelease())->toBeFalse();
    });

    it('ignores the attempt limit while a retry deadline is set and still ahead', function (): void {
        $clock = new FakeClock('2026-10-31 12:00:00');
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(maxAttempts: 3), 500);
        $job->setRetryDeadline(new DateTimeImmutable('2026-10-31 18:00:00'));
        $job->release(Duration::fromSeconds(30));

        $decision = createRetryPolicy($clock)->decide($job);

        expect($decision->shouldRelease())->toBeTrue()
            ->and($decision->delay)->toEqual(Duration::fromSeconds(30))
            ->and(createRetryPolicy($clock)->limitReached($job))->toBeNull();
    });

    it('fails a job whose retry deadline has passed', function (): void {
        $clock = new FakeClock('2026-10-31 12:00:00');
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(), 1);
        $job->setRetryDeadline(new DateTimeImmutable('2026-10-31 18:00:00'));
        $job->release(Duration::fromSeconds(30));
        $policy = createRetryPolicy($clock);

        expect($policy->decide($job)->shouldRelease())->toBeTrue();

        $clock->setNow('2026-10-31 18:00:01');
        $decision = $policy->decide($job);

        expect($decision->shouldRelease())->toBeFalse()
            ->and($decision->failure)->toBeInstanceOf(JobRetryDeadlinePassedException::class)
            ->and($decision->failure?->getMessage())->toContain('2026-10-31T18:00:00');
    });

    it('fails a job once its exceptions reach maxExceptions', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(maxExceptions: 2), 1, failing: true);
        $policy = createRetryPolicy();

        expect($policy->decide($job, new RuntimeException('boom'))->shouldRelease())->toBeTrue();

        attemptRetryPolicyJob($job, 1, failing: true);
        $decision = $policy->decide($job, new RuntimeException('boom'));

        expect($decision->shouldRelease())->toBeFalse()
            ->and($decision->failure)->toBeInstanceOf(JobExceptionsExhaustedException::class)
            ->and($decision->failure?->getMessage())->toContain('2 of its 2 allowed exceptions');
    });

    it('fails the first exception of a job with maxExceptions 1 and a retry deadline', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(maxExceptions: 1), 200);
        $job->setRetryDeadline(new DateTimeImmutable('2026-10-31 18:00:00'));
        attemptRetryPolicyJob($job, 1, failing: true);

        $decision = createRetryPolicy()->decide($job, new RuntimeException('boom'));

        expect($decision->failure)->toBeInstanceOf(JobExceptionsExhaustedException::class);
    });

    it('checks the deadline first, then maxExceptions, then maxAttempts', function (): void {
        $clock = new FakeClock('2026-10-31 12:00:00');
        $policy = createRetryPolicy($clock);

        $everyLimit = attemptRetryPolicyJob(
            new RetryPolicyTestJob(maxAttempts: 1, maxExceptions: 1),
            1,
            failing: true,
        );
        $everyLimit->setRetryDeadline(new DateTimeImmutable('2026-10-31 11:00:00'));

        $exceptionsAndAttempts = attemptRetryPolicyJob(
            new RetryPolicyTestJob(maxAttempts: 1, maxExceptions: 1),
            1,
            failing: true,
        );

        expect($policy->limitReached($everyLimit))->toBeInstanceOf(JobRetryDeadlinePassedException::class)
            ->and($policy->limitReached($exceptionsAndAttempts))->toBeInstanceOf(
                JobExceptionsExhaustedException::class,
            );
    });

    it('fails a job whose backoff is invalid instead of releasing it', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: -5), 1, failing: true);

        $decision = createRetryPolicy()->decide($job, new RuntimeException('boom'));

        expect($decision->shouldRelease())->toBeFalse()
            ->and($decision->failure)->toBeInstanceOf(QueueException::class)
            ->and($decision->failure?->getMessage())->toContain('Invalid queue backoff');
    });

    it(
        'computes the backoff from the job, then the queue.backoff config, then the exponential curve',
        function (): void {
            $policy = createRetryPolicy(values: ['queue.backoff' => [5, 10]]);

            expect($policy->backoffFor(attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: 7), 1)))->toEqual(
                Duration::fromSeconds(7),
            )
                ->and($policy->backoffFor(attemptRetryPolicyJob(new RetryPolicyTestJob(backoff: [1, 2, 3]), 2)))
                ->toEqual(Duration::fromSeconds(2))
                ->and($policy->backoffFor(attemptRetryPolicyJob(new RetryPolicyTestJob(), 3)))
                ->toEqual(Duration::fromSeconds(10))
                ->and(createRetryPolicy()->backoffFor(attemptRetryPolicyJob(new RetryPolicyTestJob(), 2)))
                ->toEqual(Duration::fromSeconds(40));
        },
    );
});

describe('RetryPolicy at reservation', function (): void {
    it('reports attempts used up at reservation as reservations lost to crashed workers', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(maxAttempts: 2), 2);
        $job->setId('job-7');

        $failure = createRetryPolicy()->limitReachedOnReservation($job);

        expect($failure)->toBeInstanceOf(JobAttemptsExhaustedException::class)
            ->and($failure?->getMessage())->toContain('after worker crash or timeout')
            ->and($failure?->getMessage())->toContain('2 of 2 attempts');
    });

    it('reports a passed retry deadline at reservation unchanged', function (): void {
        $clock = new FakeClock('2026-10-31 12:00:00');
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(), 1);
        $job->setRetryDeadline(new DateTimeImmutable('2026-10-31 11:00:00'));

        expect(createRetryPolicy($clock)->limitReachedOnReservation($job))
            ->toBeInstanceOf(JobRetryDeadlinePassedException::class);
    });

    it('returns null at reservation for a job that may still run', function (): void {
        $job = attemptRetryPolicyJob(new RetryPolicyTestJob(maxAttempts: 3), 2);

        expect(createRetryPolicy()->limitReachedOnReservation($job))->toBeNull();
    });
});

describe('RetryDecision', function (): void {
    it('rejects a negative retry decision Duration with QueueException', function (): void {
        expect(fn () => RetryDecision::release(Duration::fromSeconds(5)->negate()))
            ->toThrow(QueueException::class, 'Invalid retry delay');
    });

    it('rejects a negative release delay', function (): void {
        RetryDecision::release(Duration::fromSeconds(1)->negate());
    })->throws(QueueException::class);
});
