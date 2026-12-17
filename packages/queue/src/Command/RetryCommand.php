<?php

declare(strict_types=1);

namespace Marko\Queue\Command;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Queue\Exceptions\QueueException;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\JobEnvelope;
use Marko\Queue\JobInterface;
use Marko\Queue\JobMethods;
use Marko\Queue\PushResult;
use Marko\Queue\QueueInterface;
use ReflectionException;

/** @noinspection PhpUnused */
#[Command(name: 'queue:retry', description: 'Retry failed jobs', flags: ['all'])]
readonly class RetryCommand implements CommandInterface
{
    public function __construct(
        private FailedJobRepositoryInterface $failedJobRepository,
        private QueueInterface $queue,
        private JobEnvelope $jobEnvelope,
    ) {}

    /**
     * @throws SerializationException|ReflectionException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        if ($input->hasOption('all')) {
            return $this->retryAll($output);
        }

        $jobId = $input->getArgument(0);

        if ($jobId === null) {
            $output->writeLine('Please provide a job ID or use --all flag.');

            return 1;
        }

        return $this->retryJob($jobId, $output);
    }

    /**
     * @throws SerializationException|ReflectionException
     */
    private function retryAll(
        Output $output,
    ): int {
        $failedJobs = $this->failedJobRepository->all();

        if ($failedJobs === []) {
            $output->writeLine('No failed jobs to retry.');

            return 0;
        }

        // An empty or malformed key is a configuration error: it must stop the command, not mark every row as bad
        $this->jobEnvelope->wrap('');

        $count = 0;
        $skipped = 0;

        foreach ($failedJobs as $failedJob) {
            try {
                $job = $this->unserializeJob($failedJob);
            } catch (SerializationException) {
                $output->writeLine($this->unverifiedMessage($failedJob->id));
                $skipped++;

                continue;
            }

            if (!$job instanceof JobInterface) {
                $output->writeLine($this->notRetryableMessage($failedJob->id, $job));
                $skipped++;

                continue;
            }

            // Not around push(): a broker that is down must stop the command, not be reported once per row
            try {
                JobMethods::validate($job);
            } catch (QueueException $exception) {
                $output->writeLine($this->unusableJobMessage($failedJob->id, $exception));
                $skipped++;

                continue;
            }

            $this->resetForRetry($job);
            $result = $this->queue->push($job, $failedJob->queue);

            if (!$result->pushed) {
                $output->writeLine($this->notPushedMessage($failedJob->id, $result));
                $skipped++;

                continue;
            }

            $this->failedJobRepository->delete($failedJob->id);
            $count++;
        }

        $output->writeLine("$count jobs pushed back to queue.");

        if ($skipped > 0) {
            $output->writeLine($skipped === 1 ? '1 job skipped.' : "$skipped jobs skipped.");

            return 1;
        }

        return 0;
    }

    /**
     * @throws SerializationException
     */
    private function retryJob(
        string $jobId,
        Output $output,
    ): int {
        $failedJob = $this->failedJobRepository->find($jobId);

        if ($failedJob === null) {
            $output->writeLine("Job $jobId not found.");

            return 1;
        }

        $job = $this->unserializeJob($failedJob);

        if (!$job instanceof JobInterface) {
            $output->writeLine($this->notRetryableMessage($jobId, $job));

            return 1;
        }

        $this->resetForRetry($job);
        $result = $this->queue->push($job, $failedJob->queue);

        // A skipped push queued nothing, so the failed-job row is all that is left of the job
        if (!$result->pushed) {
            $output->writeLine($this->notPushedMessage($jobId, $result));

            return 1;
        }

        $this->failedJobRepository->delete($jobId);

        $output->writeLine("Job $jobId pushed back to queue.");

        return 0;
    }

    /**
     * Give a failed job a fresh start: no attempts, no exceptions, no release request, and no retry
     * deadline, so a RetryUntilInterface job gets a new deadline when it is pushed again instead of
     * failing straight away on the one it already passed.
     */
    private function resetForRetry(
        JobInterface $job,
    ): void {
        $job->resetAttempts();
        $job->resetExceptions();
        $job->clearRetryDeadline();
        $job->clearRelease();
    }

    /**
     * Verify the payload's signature and unserialize it. The result is not always a job: the
     * worker stores a placeholder array for a job whose payload could not be serialized.
     *
     * @throws SerializationException
     */
    private function unserializeJob(
        FailedJob $failedJob,
    ): mixed {
        return unserialize($this->jobEnvelope->verifyAndUnwrap($failedJob->payload));
    }

    private function notPushedMessage(
        string $jobId,
        PushResult $result,
    ): string {
        return "Job $jobId was not pushed back to queue: $result->skipReason "
            . 'Its failed-job record is kept; retry it again later.';
    }

    private function unverifiedMessage(
        string $jobId,
    ): string {
        return "Job $jobId cannot be retried: its payload could not be verified with encryption.key or a key in "
            . 'encryption.previous_keys, so it was not unserialized. The failed-job record is kept. To retry it, list '
            . 'the key it was stored under in ENCRYPTION_PREVIOUS_KEYS, unless that key leaked.';
    }

    private function unusableJobMessage(
        string $jobId,
        QueueException $exception,
    ): string {
        return "Job $jobId cannot be retried: {$exception->getMessage()} {$exception->getContext()}";
    }

    private function notRetryableMessage(
        string $jobId,
        mixed $payload,
    ): string {
        if (
            is_array($payload)
            && is_string($payload['class'] ?? null)
            && is_string($payload['serialization_error'] ?? null)
        ) {
            return "Job $jobId cannot be retried: its payload could not be serialized when it failed "
                . "({$payload['class']}: {$payload['serialization_error']}). "
                . 'Remove closures, resources and live services from the job, then dispatch it again.';
        }

        if (
            is_array($payload)
            && is_string($payload['undecodable_payload'] ?? null)
        ) {
            return "Job $jobId cannot be retried: its payload could not be verified or decoded when it was popped "
                . 'from the queue, so it was never unserialized. The original payload is kept in the failed-job '
                . 'record for manual recovery (for example with the previous app key).';
        }

        return "Job $jobId cannot be retried: its payload is not a queue job ("
            . get_debug_type($payload) . ').';
    }
}
