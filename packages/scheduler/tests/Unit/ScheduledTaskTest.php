<?php

declare(strict_types=1);

use Marko\Scheduler\CronExpression;
use Marko\Scheduler\Exceptions\InvalidCronExpressionException;
use Marko\Scheduler\ScheduledTask;

it('creates ScheduledTask with callable and cron expression', function (): void {
    $task = new ScheduledTask(fn (): string => 'result');

    expect($task->getExpression())->toBe('* * * * *')
        ->and($task->getCallback())->toBeInstanceOf(Closure::class)
        ->and($task->run())->toBe('result');
});

it('sets every minute frequency', function (): void {
    $task = new ScheduledTask(fn (): null => null);
    $task->everyMinute();

    expect($task->getExpression())->toBe('* * * * *');
});

it('sets hourly frequency', function (): void {
    $task = new ScheduledTask(fn (): null => null);
    $task->hourly();

    expect($task->getExpression())->toBe('0 * * * *');
});

it('sets daily frequency', function (): void {
    $task = new ScheduledTask(fn (): null => null);
    $task->daily();

    expect($task->getExpression())->toBe('0 0 * * *');
});

it('sets weekly frequency', function (): void {
    $task = new ScheduledTask(fn (): null => null);
    $task->weekly();

    expect($task->getExpression())->toBe('0 0 * * 0');
});

it('sets custom cron expression', function (): void {
    $task = new ScheduledTask(fn (): null => null);
    $task->cron('15 3 * * 1');

    expect($task->getExpression())->toBe('15 3 * * 1');
});

it('throws from cron() when the expression is invalid', function (): void {
    $task = new ScheduledTask(fn (): null => null);

    expect(fn () => $task->cron('99 * * * *'))
        ->toThrow(InvalidCronExpressionException::class)
        ->and($task->getExpression())->toBe('* * * * *');
});

it('accepts the expression of every frequency helper', function (): void {
    $tasks = [
        new ScheduledTask(fn (): null => null)->everyMinute(),
        new ScheduledTask(fn (): null => null)->everyFiveMinutes(),
        new ScheduledTask(fn (): null => null)->everyTenMinutes(),
        new ScheduledTask(fn (): null => null)->everyFifteenMinutes(),
        new ScheduledTask(fn (): null => null)->everyThirtyMinutes(),
        new ScheduledTask(fn (): null => null)->hourly(),
        new ScheduledTask(fn (): null => null)->daily(),
        new ScheduledTask(fn (): null => null)->weekly(),
        new ScheduledTask(fn (): null => null)->monthly(),
        new ScheduledTask(fn (): null => null)->dailyAt('03:30'),
        new ScheduledTask(fn (): null => null)->at('23:59'),
        new ScheduledTask(fn (): null => null)->twiceDaily(1, 13, 15),
        new ScheduledTask(fn (): null => null)->weeklyOn(7, '08:05'),
        new ScheduledTask(fn (): null => null)->monthlyOn(31, '00:00'),
    ];

    foreach ($tasks as $task) {
        CronExpression::validate($task->getExpression());
    }

    expect($tasks)->toHaveCount(14);
});

it('has marko module flag in composer.json', function (): void {
    $composerPath = dirname(__DIR__, 2) . '/composer.json';
    $composer = json_decode(file_get_contents($composerPath), true);

    expect($composer['extra']['marko']['module'])->toBeTrue()
        ->and($composer['name'])->toBe('marko/scheduler');
});
