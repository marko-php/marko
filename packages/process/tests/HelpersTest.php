<?php

declare(strict_types=1);

it('processWaitUntil returns true as soon as the condition holds', function (): void {
    $calls = 0;

    expect(processWaitUntil(function () use (&$calls): bool {
        $calls++;

        return $calls >= 3;
    }))->toBeTrue()
        ->and($calls)->toBe(3);
});

it('processWaitUntil returns false when the limit passes first', function (): void {
    expect(processWaitUntil(fn (): bool => false, limitSeconds: 0.05))->toBeFalse();
});

it('processIsGone is false for a running process and true once it is gone', function (): void {
    $process = proc_open(['sleep', '30'], [], $pipes);
    $pid = proc_get_status($process)['pid'];

    expect(processIsGone($pid))->toBeFalse();

    proc_terminate($process);
    proc_close($process);

    expect(processWaitUntil(fn (): bool => processIsGone($pid)))->toBeTrue();
});

it('processIsGone counts a zombie as gone', function (): void {
    $process = proc_open(['true'], [], $pipes);
    $pid = proc_get_status($process)['pid'];

    // Not reaped yet, so the child stays a zombie until proc_close().
    expect(processWaitUntil(fn (): bool => processIsGone($pid)))->toBeTrue();

    proc_close($process);
});
