<?php

declare(strict_types=1);

namespace Marko\Queue\Command;

use Marko\Core\Attributes\Command;
use Marko\Core\Command\CommandInterface;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Queue\Exceptions\SerializationException;
use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\JobEnvelope;

/** @noinspection PhpUnused */
#[Command(name: 'queue:failed', description: 'List all failed jobs')]
readonly class FailedCommand implements CommandInterface
{
    private const int MIN_JOB_WIDTH = 20;

    public function __construct(
        private FailedJobRepositoryInterface $failedJobRepository,
        private JobEnvelope $jobEnvelope,
    ) {}

    /**
     * @throws SerializationException
     */
    public function execute(
        Input $input,
        Output $output,
    ): int {
        $failedJobs = $this->failedJobRepository->all();

        if (count($failedJobs) === 0) {
            $output->writeLine('No failed jobs.');

            return 0;
        }

        // An empty or malformed key is a configuration error: wrap() throws for it, so no row is marked Unverified
        $this->jobEnvelope->wrap('');

        $jobClasses = array_map(
            fn (FailedJob $job): string => $this->extractJobClass($job->payload),
            array_values($failedJobs),
        );
        $jobWidth = max(self::MIN_JOB_WIDTH, ...array_map(strlen(...), $jobClasses));
        $border = '+--------------------------------------+----------+-'
            . str_repeat('-', $jobWidth)
            . '-+---------------------+';

        // Display header
        $output->writeLine($border);
        $output->writeLine(sprintf(
            '| ID                                   | Queue    | %-' . $jobWidth . 's | Failed At           |',
            'Job',
        ));
        $output->writeLine($border);

        // Display failed jobs
        foreach (array_values($failedJobs) as $index => $job) {
            $failedAt = $job->failedAt->format('Y-m-d H:i:s');

            $output->writeLine(sprintf(
                '| %-36s | %-8s | %-' . $jobWidth . 's | %-19s |',
                $job->id,
                $this->truncate($job->queue, 8),
                $jobClasses[$index],
                $failedAt,
            ));
        }

        $output->writeLine($border);

        // Display total count
        $count = count($failedJobs);
        $jobWord = $count === 1 ? 'job' : 'jobs';
        $output->writeLine("Total: $count failed $jobWord");

        return 0;
    }

    private function extractJobClass(
        string $payload,
    ): string {
        try {
            $inner = $this->jobEnvelope->verifyAndUnwrap($payload);
        } catch (SerializationException) {
            return 'Unverified';
        }

        if (preg_match('/^O:\d+:"([^"]+)":/', $inner, $matches) === 1) {
            return $matches[1];
        }

        $data = @unserialize($inner, ['allowed_classes' => false]);

        if (
            is_array($data)
            && is_string($data['class'] ?? null)
        ) {
            return $data['class'];
        }

        return 'Unknown';
    }

    private function truncate(
        string $value,
        int $maxLength,
    ): string {
        if (strlen($value) <= $maxLength) {
            return $value;
        }

        return substr($value, 0, $maxLength - 3) . '...';
    }
}
