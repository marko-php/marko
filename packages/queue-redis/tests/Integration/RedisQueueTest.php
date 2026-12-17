<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobIdGenerator;
use Marko\Queue\QueueInterface;
use Marko\Queue\Redis\Tests\Fixtures\IntegrationRedis;
use Marko\Queue\Redis\Tests\Fixtures\QueueHarness;
use Marko\Queue\Redis\Tests\Fixtures\TestJob;
use Time\Duration;

/*
 * Runs RedisQueue against a real Redis server (see IntegrationRedis for the environment variables). Every test
 * gets its own key prefix through QueueHarness and deletes its keys afterwards.
 */

pest()->group('integration-services');

beforeEach(function (): void {
    if (IntegrationRedis::unavailable()) {
        $this->markTestSkipped(IntegrationRedis::skipReason());
    }

    TestJob::$handled = [];
    $this->harnesses = [];
    $this->harness = function (array $config = []): QueueHarness {
        return $this->harnesses[] = new QueueHarness($config);
    };
});

afterEach(function (): void {
    foreach ($this->harnesses ?? [] as $harness) {
        $harness->flush();
    }
});

/**
 * Run a PHP fixture script in a child process with the test autoloader as its first argument.
 *
 * @param list<string> $arguments
 * @return array{0: resource, 1: array<int, resource>}
 */
function startRedisQueueChild(
    string $script,
    array $arguments,
): array {
    $autoload = dirname(new ReflectionClass(ClassLoader::class)->getFileName(), 2) . '/autoload.php';
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . "/Fixtures/$script", $autoload, ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );

    expect($process)->toBeResource();

    return [$process, $pipes];
}

/**
 * Wait for a child process and return its output, failing the test when it exited with an error.
 *
 * @param array{0: resource, 1: array<int, resource>} $child
 */
function finishRedisQueueChild(
    array $child,
): string {
    [$process, $pipes] = $child;
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0, "child process failed: $errors");

    return $output;
}

describe('RedisQueue push and pop', function (): void {
    it('pops a pushed job with its id, its data and the attempt it starts', function (): void {
        $queue = ($this->harness)()->queue();

        $result = $queue->push(new TestJob('hello'));
        $job = $queue->pop();

        expect($result->pushed)->toBeTrue()
            ->and($job)->toBeInstanceOf(TestJob::class)
            ->and($job->id)->toBe($result->id)
            ->and($job->message)->toBe('hello')
            ->and($job->attempts)->toBe(0)
            ->and($queue->pop())->toBeNull();
    });

    it('gives a pushed job the id from the bound JobIdGenerator', function (): void {
        $harness = ($this->harness)();
        $harness->container->instance(JobIdGenerator::class, new class () extends JobIdGenerator
        {
            public function generate(): string
            {
                return 'fixed-job-id';
            }
        });

        expect($harness->queue()->push(new TestJob())->id)->toBe('fixed-job-id')
            ->and($harness->queue()->pop()?->id)->toBe('fixed-job-id');
    });

    it('pops jobs in the order they were pushed', function (): void {
        $queue = ($this->harness)()->queue();

        $queue->push(new TestJob('first'));
        $queue->push(new TestJob('second'));

        expect($queue->pop()?->message)->toBe('first')
            ->and($queue->pop()?->message)->toBe('second');
    });

    it('keeps named queues apart and uses queue.queue when no queue is given', function (): void {
        $harness = ($this->harness)(['queue.queue' => 'emails']);
        $queue = $harness->queue();

        $queue->push(new TestJob('email'));
        $queue->push(new TestJob('report'), 'reports');

        expect($harness->client()->llen($harness->prefix . 'queues:emails'))->toBe(1)
            ->and($queue->pop('reports')?->message)->toBe('report')
            ->and($queue->pop('reports'))->toBeNull()
            ->and($queue->pop()?->message)->toBe('email');
    });

    it('returns null from an empty queue and leaves no keys behind', function (): void {
        $harness = ($this->harness)();

        expect($harness->queue()->pop())->toBeNull()
            ->and($harness->client()->keys($harness->prefix . '*'))->toBeEmpty();
    });
});

describe('RedisQueue delayed jobs', function (): void {
    it('makes a delayed job available once its delay has passed', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();

        $queue->later(Duration::fromSeconds(60), new TestJob('later'));

        expect($queue->pop())->toBeNull()
            ->and($queue->size())->toBe(0);

        $harness->clock->travel('+59 seconds');

        expect($queue->pop())->toBeNull();

        $harness->clock->travel('+1 second');

        expect($queue->size())->toBe(1)
            ->and($queue->pop()?->message)->toBe('later');
    });

    it('scores a job pushed later at now plus the delay in whole seconds', function (): void {
        $harness = ($this->harness)();
        $id = $harness->queue()->later(Duration::fromSeconds(90), new TestJob('later'))->id;

        expect((int) $harness->client()->zscore($harness->prefix . 'queues:default:delayed', $id))
            ->toBe($harness->clock->now()->getTimestamp() + 90);
    });

    it('queues a job with a zero delay as ready', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();

        $queue->later(Duration::fromSeconds(0), new TestJob('now'));

        expect($harness->client()->zcard($harness->prefix . 'queues:default:delayed'))->toBe(0)
            ->and($queue->size())->toBe(1)
            ->and($queue->pop()?->message)->toBe('now');
    });

    it('rounds a sub-second delay up to one second', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();
        $id = $queue->later(Duration::fromMilliseconds(200), new TestJob('soon'))->id;

        expect((int) $harness->client()->zscore($harness->prefix . 'queues:default:delayed', $id))
            ->toBe($harness->clock->now()->getTimestamp() + 1)
            ->and($queue->pop())->toBeNull();

        $harness->clock->travel('+1 second');

        expect($queue->pop()?->message)->toBe('soon');
    });

    it('pops a ready job while a delayed job is still waiting', function (): void {
        $queue = ($this->harness)()->queue();

        $queue->later(Duration::fromSeconds(300), new TestJob('later'));
        $queue->push(new TestJob('now'));

        expect($queue->pop()?->message)->toBe('now')
            ->and($queue->pop())->toBeNull();
    });
});

describe('RedisQueue release', function (): void {
    it(
        'stores the released job with its attempts and exceptions and makes it available after the delay',
        function (): void {
            $harness = ($this->harness)();
            $queue = $harness->queue();
            $queue->push(new TestJob('retry'));

            // As the worker does: count the attempt it runs, and the exception it threw
            $job = $queue->pop();
            $job->incrementAttempts();
            $job->incrementExceptions();

            expect($queue->release($job, Duration::fromSeconds(30)))->toBeTrue()
                ->and($queue->pop())->toBeNull();

            $harness->clock->travel('+30 seconds');
            $retried = $queue->pop();

            expect($retried?->id)->toBe($job->id)
                ->and($retried->attempts)->toBe(1)
                ->and($retried->exceptions)->toBe(1);
        },
    );

    it('makes a released job ready again after the release Duration', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();
        $queue->push(new TestJob('again'));
        $job = $queue->pop();

        $queue->release($job, Duration::fromMilliseconds(30_500));

        expect((int) $harness->client()->zscore($harness->prefix . 'queues:default:delayed', $job->id))
            ->toBe($harness->clock->now()->getTimestamp() + 31)
            ->and($queue->pop())->toBeNull();

        $harness->clock->travel('+30 seconds');

        expect($queue->pop())->toBeNull();

        $harness->clock->travel('+1 second');

        expect($queue->pop()?->message)->toBe('again');
    });

    it('throws InvalidDurationException for a negative delay', function (): void {
        $queue = ($this->harness)()->queue();
        $negative = Duration::fromSeconds(5)->negate();
        $queue->push(new TestJob('reserved'));
        $job = $queue->pop();

        expect(fn () => $queue->later($negative, new TestJob('later')))->toThrow(InvalidDurationException::class)
            ->and(fn () => $queue->release($job, $negative))->toThrow(InvalidDurationException::class);
    });

    it('makes a job released without a delay available straight away', function (): void {
        $queue = ($this->harness)()->queue();
        $queue->push(new TestJob('again'));

        $queue->release($queue->pop());

        expect($queue->pop()?->message)->toBe('again');
    });

    it('returns false for a job that is not reserved', function (): void {
        $queue = ($this->harness)()->queue();
        $queue->push(new TestJob());
        $job = $queue->pop();
        $queue->delete($job->id);

        expect($queue->release($job))->toBeFalse()
            ->and($queue->release(new TestJob()))->toBeFalse();
    });
});

describe('RedisQueue reservations', function (): void {
    it('puts back a job reserved by a crashed worker once queue.retry_after expires', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();
        $id = $queue->push(new TestJob('crash'))->id;

        // A worker reserves the job and dies before completing or releasing it
        $queue->pop();
        $harness->clock->travel('+89 seconds');

        expect($queue->pop())->toBeNull();

        $harness->clock->travel('+1 second');
        $job = $queue->pop();

        expect($job?->id)->toBe($id)
            ->and($job->attempts)->toBe(1);
    });

    it('holds a reservation for the retry_after of the queue the job was popped from', function (): void {
        $harness = ($this->harness)(['queue.queues' => ['engine' => ['retry_after' => 3900]]]);
        $queue = $harness->queue();
        $engineId = $queue->push(new TestJob('render'), 'engine')->id;
        $defaultId = $queue->push(new TestJob('mail'))->id;

        $queue->pop('engine');
        $queue->pop();
        $harness->clock->travel('+90 seconds');

        $defaultReclaimed = $queue->pop()?->id;
        $engineWithinWindow = $queue->pop('engine');
        $harness->clock->travel('+3810 seconds');

        expect($defaultReclaimed)->toBe($defaultId)
            ->and($engineWithinWindow)->toBeNull()
            ->and($queue->pop('engine')?->id)->toBe($engineId);
    });

    it('fails a job whose attempts were all reserved by crashed workers', function (): void {
        $harness = ($this->harness)(['queue.max_attempts' => 2]);
        $queue = $harness->queue();
        $id = $queue->push(new TestJob())->id;

        $queue->pop();
        $harness->clock->travel('+90 seconds');
        $second = $queue->pop();
        $harness->clock->travel('+90 seconds');

        expect($second?->id)->toBe($id)
            ->and($harness->failedJobs()->count())->toBe(0)
            ->and($queue->pop())->toBeNull()
            ->and($harness->failedJobs()->find($id)?->exception)->toContain('after worker crash or timeout')
            ->and($harness->client()->exists($harness->prefix . "jobs:$id"))->toBe(0);
    });

    it('never hands the same job to two concurrent workers', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();
        $pushed = [];

        foreach (range(1, 60) as $i) {
            $pushed[] = $queue->push(new TestJob("job-$i"))->id;
        }

        $startAt = (string) (microtime(true) + 0.5);
        $children = array_map(
            fn (): array => startRedisQueueChild('pop-worker.php', [$harness->prefix, $startAt]),
            range(1, 6),
        );
        $popped = [];

        foreach ($children as $child) {
            $popped = [...$popped, ...array_filter(explode("\n", finishRedisQueueChild($child)))];
        }

        sort($pushed);
        sort($popped);

        expect($popped)->toBe($pushed);
    });
});

/**
 * Push job A, then job B, and overwrite A's stored payload.
 *
 * @return array{queue: QueueInterface, idA: string, idB: string}
 */
function redisQueueWithPoisonedFirstJob(
    QueueHarness $harness,
    string $poisonedPayload,
): array {
    $queue = $harness->queue();
    $idA = $queue->push(new TestJob('A'))->id;
    $idB = $queue->push(new TestJob('B'))->id;
    $harness->client()->hset($harness->prefix . "jobs:$idA", 'payload', $poisonedPayload);

    return ['queue' => $queue, 'idA' => $idA, 'idB' => $idB];
}

function redisTamperedPayload(): string
{
    // A valid-looking HMAC prefix with a body that would instantiate a class if it were ever unserialized
    return str_repeat('a', 64) . '.O:8:"EvilJob":0:{}';
}

describe('RedisQueue payloads that cannot be decoded', function (): void {
    it('pops the next job when the first payload cannot be verified on the Redis queue', function (): void {
        ['queue' => $queue, 'idB' => $idB] = redisQueueWithPoisonedFirstJob(
            ($this->harness)(),
            redisTamperedPayload(),
        );

        $popped = $queue->pop();

        expect($popped)->toBeInstanceOf(TestJob::class)
            ->and($popped->id)->toBe($idB);
    })->issue(419);

    it('removes an unverifiable payload from the Redis queue and records it as a failed job', function (): void {
        $harness = ($this->harness)();
        ['queue' => $queue, 'idA' => $idA, 'idB' => $idB] = redisQueueWithPoisonedFirstJob(
            $harness,
            redisTamperedPayload(),
        );

        $queue->pop();
        $harness->clock->travel('+91 seconds');

        expect($harness->failedJobs()->find($idA)?->queue)->toBe('default')
            ->and($harness->client()->exists($harness->prefix . "jobs:$idA"))->toBe(0)
            ->and($queue->pop()?->id)->toBe($idB)
            ->and($queue->pop())->toBeNull();
    })->issue(419);

    it('records a verified Redis queue payload that is not a job as a failed job', function (): void {
        $harness = ($this->harness)();
        $envelope = $harness->container->get(JobEnvelope::class);
        ['queue' => $queue, 'idA' => $idA, 'idB' => $idB] = redisQueueWithPoisonedFirstJob(
            $harness,
            $envelope->wrap(serialize(['not' => 'a job'])),
        );

        $popped = $queue->pop();

        expect($popped?->id)->toBe($idB)
            ->and($harness->failedJobs()->find($idA)?->exception)
            ->toContain('the payload is not a serialized JobInterface (got array)')
            ->and($harness->client()->exists($harness->prefix . "jobs:$idA"))->toBe(0);
    })->issue(419);

    it(
        'still throws when no signing key is configured, without reserving or failing the job',
        function (): void {
            $harness = ($this->harness)();
            $id = $harness->queue()->push(new TestJob('A'))->id;
            $keyless = new QueueHarness(['encryption.key' => ''], $harness->prefix);

            expect(fn () => $keyless->queue()->pop())->toThrow(SerializationException::class);

            $client = $harness->client();

            expect($client->hget($harness->prefix . "jobs:$id", 'attempts'))->toBe('0')
                ->and($client->zcard($harness->prefix . 'queues:default:reserved'))->toBe(0)
                ->and($client->llen($harness->prefix . 'queues:default'))->toBe(1)
                ->and($keyless->failedJobs()->count())->toBe(0);
        },
    )->issue(419);

    it('keeps a waiting job when a previous key is malformed', function (): void {
        $harness = ($this->harness)();
        $id = $harness->queue()->push(new TestJob('A'))->id;
        $malformed = new QueueHarness(['encryption.previous_keys' => ['not*base64']], $harness->prefix);

        expect(fn () => $malformed->queue()->pop())
            ->toThrow(SerializationException::class, 'Malformed previous encryption key');

        $client = $harness->client();

        expect($client->hget($harness->prefix . "jobs:$id", 'attempts'))->toBe('0')
            ->and($client->zcard($harness->prefix . 'queues:default:reserved'))->toBe(0)
            ->and($client->llen($harness->prefix . 'queues:default'))->toBe(1)
            ->and($malformed->failedJobs()->count())->toBe(0);
    });
});

describe('RedisQueue blocking pop', function (): void {
    it('waits up to block_for seconds on an empty queue when the caller can block', function (): void {
        $queue = ($this->harness)(['queue-redis.block_for' => 1])->queue();

        $start = microtime(true);

        expect($queue->pop(block: true))->toBeNull()
            ->and(microtime(true) - $start)->toBeGreaterThanOrEqual(0.9);
    });

    it('returns a job pushed by another process while it waits', function (): void {
        $harness = ($this->harness)(['queue-redis.block_for' => 50]);
        $queue = $harness->queue();
        $child = startRedisQueueChild('push-worker.php', [$harness->prefix, '300']);

        $start = microtime(true);
        $job = $queue->pop(block: true);
        $elapsed = microtime(true) - $start;
        finishRedisQueueChild($child);

        expect($job?->message)->toBe('pushed-while-waiting')
            ->and($elapsed)->toBeLessThan(30.0);
    });

    it('returns straight away when the caller cannot block', function (): void {
        $queue = ($this->harness)(['queue-redis.block_for' => 50])->queue();

        $start = microtime(true);

        expect($queue->pop())->toBeNull()
            ->and(microtime(true) - $start)->toBeLessThan(30.0);
    });

    it('returns straight away when block_for is 0', function (): void {
        $queue = ($this->harness)(['queue-redis.block_for' => 0])->queue();

        $start = microtime(true);

        expect($queue->pop(block: true))->toBeNull()
            ->and(microtime(true) - $start)->toBeLessThan(30.0);
    });
});

describe('RedisQueue size, clear and delete', function (): void {
    it('counts ready jobs and delayed jobs that are due, not reserved or future ones', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();
        $queue->push(new TestJob('reserved'));
        $queue->pop();
        $queue->push(new TestJob('ready'));
        $queue->later(Duration::fromSeconds(10), new TestJob('due'));
        $queue->later(Duration::fromSeconds(600), new TestJob('future'));
        $harness->clock->travel('+10 seconds');

        expect($queue->size())->toBe(2)
            ->and($queue->size('other'))->toBe(0);
    });

    it('clears ready, delayed and reserved jobs and returns how many it removed', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();
        $queue->push(new TestJob('reserved'));
        $queue->pop();
        $queue->push(new TestJob('ready'));
        $queue->later(Duration::fromSeconds(600), new TestJob('delayed'));
        $kept = $queue->push(new TestJob('other'), 'other')->id;

        expect($queue->clear())->toBe(3)
            ->and($queue->pop())->toBeNull()
            ->and($harness->client()->keys($harness->prefix . 'jobs:*'))->toBe([$harness->prefix . "jobs:$kept"])
            ->and($queue->size('other'))->toBe(1);
    });

    it('deletes a job wherever it is and returns false for an unknown id', function (): void {
        $harness = ($this->harness)();
        $queue = $harness->queue();
        $queue->push(new TestJob('reserved'));
        $reserved = $queue->pop()->id;
        $ready = $queue->push(new TestJob('ready'))->id;
        $delayed = $queue->later(Duration::fromSeconds(60), new TestJob('delayed'))->id;
        expect($queue->delete($ready))->toBeTrue()
            ->and($queue->delete($delayed))->toBeTrue()
            ->and($queue->delete($reserved))->toBeTrue()
            ->and($queue->delete($reserved))->toBeFalse()
            ->and($queue->delete('unknown'))->toBeFalse();

        $harness->clock->travel('+90 seconds');

        expect($queue->pop())->toBeNull()
            ->and($harness->client()->keys($harness->prefix . 'jobs:*'))->toBeEmpty();
    });
});
