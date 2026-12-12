<?php

declare(strict_types=1);

namespace Marko\Queue\Sync\Tests\Fixtures;

use Marko\Queue\FailedJob;
use Marko\Queue\FailedJobRepositoryInterface;

class StoredJobFailedJobRepository implements FailedJobRepositoryInterface
{
    /** @var array<string, FailedJob> */
    private array $failedJobs = [];

    public function store(
        FailedJob $failedJob,
    ): void {
        $this->failedJobs[$failedJob->id] = $failedJob;
    }

    public function all(): array
    {
        return array_values($this->failedJobs);
    }

    public function find(
        string $id,
    ): ?FailedJob {
        return $this->failedJobs[$id] ?? null;
    }

    public function delete(
        string $id,
    ): bool {
        $exists = isset($this->failedJobs[$id]);
        unset($this->failedJobs[$id]);

        return $exists;
    }

    public function clear(): int
    {
        $count = count($this->failedJobs);
        $this->failedJobs = [];

        return $count;
    }

    public function count(): int
    {
        return count($this->failedJobs);
    }
}
