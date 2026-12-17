<?php

declare(strict_types=1);

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Container\Container;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Queue\Command\FailedCommand;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobHandler;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\Job;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobInterface;
use Marko\Queue\JobRunner;
use Marko\Queue\Tests\Command\Helpers;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeEventDispatcher;
use Marko\Testing\Fake\FakeLogger;

class FailedListSendInvoiceJob extends Job
{
    public function handle(): void {}
}

class FailedListWakeupJob extends Job
{
    /** @var list<string> */
    public static array $woken = [];

    public function handle(): void {}

    /** @noinspection PhpUnused - Invoked by unserialize() */
    public function __wakeup(): void
    {
        self::$woken[] = 'woken';
    }
}

class FailedListClosureJob extends Job
{
    public function __construct(
        public readonly Closure $callback,
    ) {}

    public function handle(): void {}
}

function createFailedCommandEnvelope(
    string $key = 'test-key-for-failed-command',
): JobEnvelope {
    return new JobEnvelope(
        new EncryptionConfig(new FakeConfigRepository(['encryption.key' => $key, 'encryption.previous_keys' => []])),
    );
}

/**
 * Execute FailedCommand and return output.
 *
 * @return array{output: string, exitCode: int}
 */
function executeFailedCommand(
    FailedCommand $command,
): array {
    ['stream' => $stream, 'output' => $output] = Helpers::createOutputStream();
    $input = new Input(['marko', 'queue:failed']);

    $exitCode = $command->execute($input, $output);
    $result = Helpers::getOutputContent($stream);

    return ['output' => $result, 'exitCode' => $exitCode];
}

/**
 * Create a FailedJob with an HMAC-signed payload containing an array with 'class' key.
 */
function createWrappedFailedJobWithClass(
    string $id,
    string $class,
    JobEnvelope $envelope,
): FailedJob {
    return new FailedJob(
        id: $id,
        queue: 'default',
        payload: $envelope->wrap(serialize(['class' => $class, 'data' => []])),
        exception: 'Connection timed out',
        failedAt: new DateTimeImmutable('2026-01-21 09:45:00'),
    );
}

/**
 * Store a job through the real FailedJobHandler, the way a worker does when it fails.
 */
function storeFailedListJob(
    FailedJobRepositoryInterface $repository,
    JobEnvelope $envelope,
    JobInterface $job,
    string $id = 'handler-job-id',
): void {
    $job->setId($id);

    new FailedJobHandler(
        $repository,
        $envelope,
        new JobRunner(new Container(), new FakeEventDispatcher()),
        new FakeEventDispatcher(),
        new FakeClock(),
        new FakeLogger(),
    )->handle($job, 'default', new RuntimeException('boom'));
}

it('registers as queue:failed command via #[Command] attribute', function (): void {
    $reflection = new ReflectionClass(FailedCommand::class);
    $attributes = $reflection->getAttributes(Command::class);

    expect($attributes)->toHaveCount(1)
        ->and($attributes[0]->newInstance()->name)->toBe('queue:failed');
});

it('implements CommandInterface', function (): void {
    $reflection = new ReflectionClass(FailedCommand::class);

    expect($reflection->implementsInterface(CommandInterface::class))->toBeTrue();
});

it('lists failed jobs', function (): void {
    $envelope = createFailedCommandEnvelope();
    $failedJobs = [
        createWrappedFailedJobWithClass('a1b2c3d4-e5f6-7890-abcd-ef1234567890', 'App\\Jobs\\SendEmail', $envelope),
    ];

    $repository = Helpers::createStubFailedJobRepository($failedJobs);
    $command = new FailedCommand($repository, $envelope);
    ['output' => $output] = executeFailedCommand($command);

    expect($output)
        ->toContain('a1b2c3d4-e5f6-7890-abcd-ef1234567890')
        ->toContain('default');
});

it('shows job details', function (): void {
    $envelope = createFailedCommandEnvelope();
    $failedJobs = [
        createWrappedFailedJobWithClass('a1b2c3d4-e5f6-7890-abcd-ef1234567890', 'App\\Jobs\\SendEmail', $envelope),
    ];

    $repository = Helpers::createStubFailedJobRepository($failedJobs);
    $command = new FailedCommand($repository, $envelope);
    ['output' => $output] = executeFailedCommand($command);

    expect($output)
        ->toContain('App\\Jobs\\SendEmail')
        ->toContain('2026-01-21 09:45:00');
});

it('shows total count', function (): void {
    $envelope = createFailedCommandEnvelope();
    $failedJobs = [
        createWrappedFailedJobWithClass('a1b2c3d4-e5f6-7890-abcd-ef1234567890', 'App\\Jobs\\SendEmail', $envelope),
    ];

    $repository = Helpers::createStubFailedJobRepository($failedJobs);
    $command = new FailedCommand($repository, $envelope);
    ['output' => $output] = executeFailedCommand($command);

    expect($output)->toContain('Total: 1 failed job');
});

it('handles empty list', function (): void {
    $repository = Helpers::createStubFailedJobRepository();
    $command = new FailedCommand($repository, createFailedCommandEnvelope());
    ['output' => $output] = executeFailedCommand($command);

    expect($output)->toContain('No failed jobs');
});

it(
    'verifies the envelope before unserializing in the failed command and preserves the Unknown fallback',
    function (): void {
        $envelope = createFailedCommandEnvelope();

        // Use a serialized scalar (not a job object and not an array) — this triggers the 'Unknown' fallback
        // since extractJobClass finds neither a serialized object nor an array with a 'class' key.
        $wrappedObjectPayload = $envelope->wrap(serialize('just a string'));

        $failedJobs = [
            new FailedJob(
                id: 'obj-job-id',
                queue: 'default',
                payload: $wrappedObjectPayload,
                exception: 'Test',
                failedAt: new DateTimeImmutable('2026-01-21 09:45:00'),
            ),
        ];

        $repository = Helpers::createStubFailedJobRepository($failedJobs);
        $command = new FailedCommand($repository, $envelope);
        ['output' => $output] = executeFailedCommand($command);

        // The job class should be 'Unknown' since the payload is a scalar, not a job
        expect($output)->toContain('Unknown');
    },
);

it('lists an undecodable-payload failed job in queue:failed', function (): void {
    $envelope = createFailedCommandEnvelope();
    $repository = Helpers::createStubFailedJobRepository();
    Helpers::storeUndecodablePayload($repository, $envelope, 'poison-1', 'emails', 'tampered-bytes');

    ['output' => $output, 'exitCode' => $exitCode] = executeFailedCommand(new FailedCommand($repository, $envelope));

    expect($exitCode)->toBe(0)
        ->and($output)
        ->toContain('poison-1')
        ->toContain('emails')
        ->toContain('Unknown');
})->issue(419);

it('shows the class of a failed job stored by FailedJobHandler', function (): void {
    $envelope = createFailedCommandEnvelope();
    $repository = Helpers::createStubFailedJobRepository();
    storeFailedListJob($repository, $envelope, new FailedListSendInvoiceJob());

    ['output' => $output] = executeFailedCommand(new FailedCommand($repository, $envelope));

    expect($output)
        ->toContain(FailedListSendInvoiceJob::class)
        ->not->toContain('Unknown');
});

it('shows the class of a job whose class no longer exists', function (): void {
    $envelope = createFailedCommandEnvelope();
    $serialized = 'O:' . strlen('App\\Jobs\\RemovedJob') . ':"App\\Jobs\\RemovedJob":0:{}';
    $repository = Helpers::createStubFailedJobRepository([
        new FailedJob(
            id: 'removed-job-id',
            queue: 'default',
            payload: $envelope->wrap($serialized),
            exception: 'Test',
            failedAt: new DateTimeImmutable('2026-01-21 09:45:00'),
        ),
    ]);

    ['output' => $output] = executeFailedCommand(new FailedCommand($repository, $envelope));

    expect($output)
        ->toContain('App\\Jobs\\RemovedJob')
        ->not->toContain('Unknown');
});

it('lists failed jobs without unserializing them', function (): void {
    FailedListWakeupJob::$woken = [];
    $envelope = createFailedCommandEnvelope();
    $repository = Helpers::createStubFailedJobRepository();
    storeFailedListJob($repository, $envelope, new FailedListWakeupJob());

    ['output' => $output] = executeFailedCommand(new FailedCommand($repository, $envelope));

    expect($output)->toContain(FailedListWakeupJob::class)
        ->and(FailedListWakeupJob::$woken)->toBeEmpty();
});

it('still shows the class from an unserializable-job placeholder', function (): void {
    $envelope = createFailedCommandEnvelope();
    $repository = Helpers::createStubFailedJobRepository();
    storeFailedListJob($repository, $envelope, new FailedListClosureJob(fn (): null => null));

    ['output' => $output] = executeFailedCommand(new FailedCommand($repository, $envelope));

    expect($output)
        ->toContain(FailedListClosureJob::class)
        ->not->toContain('Unknown');
});

it('lists a row it cannot verify and goes on to the next one', function (): void {
    $envelope = createFailedCommandEnvelope();
    $repository = Helpers::createStubFailedJobRepository([
        new FailedJob(
            id: 'old-key-row',
            queue: 'default',
            payload: createFailedCommandEnvelope('a-previous-encryption-key')->wrap(serialize('anything')),
            exception: 'Test',
            failedAt: new DateTimeImmutable('2026-01-21 09:45:00'),
        ),
    ]);
    storeFailedListJob($repository, $envelope, new FailedListSendInvoiceJob(), 'good-row');

    ['output' => $output, 'exitCode' => $exitCode] = executeFailedCommand(new FailedCommand($repository, $envelope));

    expect($exitCode)->toBe(0)
        ->and($output)
        ->toContain('old-key-row')
        ->toContain('Unverified')
        ->toContain(FailedListSendInvoiceJob::class)
        ->toContain('Total: 2 failed jobs');
});

it('throws when the signing key is empty', function (): void {
    $repository = Helpers::createStubFailedJobRepository();
    storeFailedListJob($repository, createFailedCommandEnvelope(), new FailedListSendInvoiceJob());
    $command = new FailedCommand($repository, createFailedCommandEnvelope(''));
    ['stream' => $stream, 'output' => $output] = Helpers::createOutputStream();

    expect(fn () => $command->execute(new Input(['marko', 'queue:failed']), $output))
        ->toThrow(SerializationException::class)
        ->and(Helpers::getOutputContent($stream))->toBeEmpty();
});

it('shows a long namespaced class name in full', function (): void {
    $envelope = createFailedCommandEnvelope();
    $repository = Helpers::createStubFailedJobRepository([
        createWrappedFailedJobWithClass(
            'a1b2c3d4-e5f6-7890-abcd-ef1234567890',
            'App\\Billing\\Jobs\\SendInvoice',
            $envelope,
        ),
        createWrappedFailedJobWithClass('b1b2c3d4-e5f6-7890-abcd-ef1234567890', 'App\\Jobs\\Short', $envelope),
    ]);

    ['output' => $output] = executeFailedCommand(new FailedCommand($repository, $envelope));
    $tableLines = array_values(array_filter(
        explode("\n", $output),
        fn (string $line): bool => str_starts_with($line, '+')
            || str_starts_with($line, '|'),
    ));

    expect($output)->toContain('App\\Billing\\Jobs\\SendInvoice')
        ->and($tableLines)->toHaveCount(6)
        ->and(array_unique(array_map(strlen(...), $tableLines)))->toHaveCount(1);
});
