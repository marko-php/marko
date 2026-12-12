<?php

declare(strict_types=1);

use Marko\Scheduler\Exceptions\SchedulerException;
use Marko\Scheduler\ScheduledTask;
use Time\Duration;

it('does not prevent overlapping by default', function (): void {
    $task = new ScheduledTask(fn (): null => null);

    expect($task->preventsOverlapping())->toBeFalse();
});

it('expires an overlap mutex after 24 hours when no Duration is given', function (): void {
    $task = new ScheduledTask(fn (): null => null);

    $result = $task->withoutOverlapping();

    expect($result)->toBe($task)
        ->and($task->preventsOverlapping())->toBeTrue()
        ->and($task->getOverlapExpiresAfter())->toEqual(Duration::fromHours(24));
});

it('expires an overlap mutex after the Duration passed to withoutOverlapping', function (): void {
    $task = new ScheduledTask(fn (): null => null);

    $task->withoutOverlapping(Duration::fromMinutes(30));

    expect($task->getOverlapExpiresAfter())->toEqual(Duration::fromMinutes(30));
});

it('rejects an overlap expiry shorter than one minute', function (): void {
    $task = new ScheduledTask(fn (): null => null);

    $task->withoutOverlapping(Duration::fromSeconds(59));
})->throws(SchedulerException::class, 'at least 1 minute, 59 seconds given');

it('builds a stable mutex name from the expression and description', function (): void {
    $first = new ScheduledTask(fn (): null => null)->hourly()->description('Sync')->withoutOverlapping();
    $second = new ScheduledTask(fn (): string => 'other')->withoutOverlapping()->description('Sync')->hourly();
    $different = new ScheduledTask(fn (): null => null)->daily()->description('Sync')->withoutOverlapping();

    expect($first->mutexName())->toBe('schedule-' . sha1('0 * * * *' . 'Sync'))
        ->and($second->mutexName())->toBe($first->mutexName())
        ->and($different->mutexName())->not->toBe($first->mutexName());
});

it('throws a helpful SchedulerException when withoutOverlapping is used without a description', function (): void {
    $task = new ScheduledTask(fn (): null => null)->everyMinute()->withoutOverlapping();

    try {
        $task->mutexName();
        $this->fail('Expected SchedulerException');
    } catch (SchedulerException $e) {
        expect($e->getMessage())->toContain('withoutOverlapping()')
            ->and($e->getMessage())->toContain('* * * * *')
            ->and($e->getSuggestion())->toContain('description(');
    }
});
