---
title: marko/queue-sync
description: Synchronous queue driver — executes jobs immediately during the current request, ideal for development and testing.
---

Synchronous queue driver --- executes jobs immediately during the current request, ideal for development and testing. The sync driver runs jobs inline when they are pushed, with no external dependencies or background processes. Delayed jobs execute immediately. Failed jobs throw `JobFailedException` so errors surface instantly during development. Use `marko/queue-database`, `marko/queue-redis` or `marko/queue-rabbitmq` for production workloads.

Implements `QueueInterface` from [marko/queue](/docs/packages/queue/).

## Installation

```bash
composer require marko/queue-sync
```

## Usage

### Automatic Operation

Installing the package is enough. Its `module.php` binds `SyncQueue` as the `QueueInterface` implementation for you:

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\Queue\QueueInterface;
use Marko\Queue\Sync\SyncQueue;

return [
    'bindings' => [
        QueueInterface::class => SyncQueue::class,
    ],
];
```

Dispatch jobs normally --- they execute synchronously:

```php
use Marko\Queue\QueueInterface;

public function __construct(
    private readonly QueueInterface $queue,
) {}

public function process(): void
{
    // Executes immediately, throws on failure
    $this->queue->push(new SendWelcomeEmail('user@example.com'));
}
```

### Jobs With Services and Async Observers

`SyncQueue` is constructed with the `JobRunnerInterface` from [`marko/queue`](/docs/packages/queue/#running-one-attempt), which the container autowires. It runs each job through that runner, exactly as the worker does: the attempt is counted, `handle()` is called through the container, which resolves the services it type-hints for that run, and an exception is counted on the job before `JobFailedException` wraps it. `JobProcessingEvent` and `JobProcessedEvent` are dispatched around `handle()` as they are under the worker.

A job that throws has no further attempts, so `SyncQueue` hands it to the [failed-job handler](/docs/packages/queue/#when-a-job-fails-for-good) before throwing `JobFailedException`: the job's `failed()` hook runs (if it implements `FailableJobInterface`) and `JobFailedEvent` is dispatched with the queue passed to `push()`, or `queue.queue` when none was given. This is how `#[Observer(async: true)]` observers run under the sync driver. The observer is queued as an `AsyncObserverJob`, and `push()` runs it straight away against a copy of the event unwrapped from the signed envelope. If the observer throws, `dispatch()` throws a `JobFailedException`.

The failed-job handler [logs](/docs/packages/queue/#worker-logs) why the job failed. When the `JobFailedException` then leaves the request, Marko doesn't [log it](/docs/packages/log/#unexpected-exceptions) a second time.

### Failed Job Repository

The sync driver includes `NullFailedJobRepository` since jobs either succeed or throw immediately. The failed-job handler still calls `failed()` and dispatches `JobFailedEvent`; only the storing step does nothing:

```php title="module.php"
<?php

declare(strict_types=1);

use Marko\Queue\FailedJobRepositoryInterface;
use Marko\Queue\Sync\NullFailedJobRepository;

return [
    'bindings' => [
        FailedJobRepositoryInterface::class => NullFailedJobRepository::class,
    ],
];
```

## API Reference

### SyncQueue

Implements all methods from `QueueInterface`. See [marko/queue](/docs/packages/queue/) for the full contract.

| Method | Description |
|---|---|
| `__construct(JobRunnerInterface $jobRunner, FailedJobHandlerInterface $failedJobHandler, QueueConfig $config, LoggedExceptions $loggedExceptions = new LoggedExceptions())` | Autowired. Every job runs through the runner, and a job that throws goes through the failed-job handler. |
| `push(JobInterface $job, ?string $queue = null): PushResult` | Execute the job immediately through the `JobRunner` and return a pushed `PushResult` with its ID. The container resolves the services `handle()` type-hints. On failure, hands the job to the failed-job handler, then throws `JobFailedException`, or the handler's `FailedJobNotStoredException` when a bound repository can't store the job. |
| `later(Duration $delay, JobInterface $job, ?string $queue = null): PushResult` | Ignores the delay and executes immediately via `push()`. The sync driver stores nothing and runs every job at push time, so there is nothing to delay. This is the one documented exception to "throw when you can't do it": a development driver whose purpose is inline execution. |
| `pop(?string $queue = null, bool $block = false): ?JobInterface` | Always returns `null` --- no jobs are ever queued. |
| `size(?string $queue = null): int` | Always returns `0`. |
| `clear(?string $queue = null): int` | Always returns `0`. |
| `delete(string $jobId): bool` | Always returns `false` --- the sync queue never stores a job, so nothing is deleted. |
| `release(JobInterface $job, ?Duration $delay = null): bool` | Always returns `false` --- the sync queue never reserves a job, and `QueueInterface::release()` returns `false` when no reserved job matches. |

`module.php` binds `QueueInterface` straight to `SyncQueue`; there is no factory.

### NullFailedJobRepository

A no-op implementation of `FailedJobRepositoryInterface` --- since the sync driver throws on failure, there are no failed jobs to store.

| Method | Description |
|---|---|
| `store(FailedJob $failedJob): void` | No-op. |
| `all(): array` | Always returns `[]`. |
| `find(string $id): ?FailedJob` | Always returns `null`. |
| `delete(string $id): bool` | Always returns `false`. |
| `clear(): int` | Always returns `0`. |
| `count(): int` | Always returns `0`. |
