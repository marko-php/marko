<?php

declare(strict_types=1);

it('returns true as soon as the waited-for condition holds', function (): void {
    $calls = 0;

    $start = microtime(true);
    $result = devserverWaitUntil(function () use (&$calls): bool {
        $calls++;

        return $calls >= 3;
    }, timeoutSeconds: 5.0, intervalMicros: 1_000);

    expect($result)->toBeTrue()
        ->and($calls)->toBe(3)
        ->and(microtime(true) - $start)->toBeLessThan(1.0);
});

it('returns false when the waited-for condition never holds before the deadline', function (): void {
    $start = microtime(true);
    $result = devserverWaitUntil(fn (): bool => false, timeoutSeconds: 0.05, intervalMicros: 1_000);

    expect($result)->toBeFalse()
        ->and(microtime(true) - $start)->toBeGreaterThanOrEqual(0.05);
});

it('reports a process group as not alive when it does not exist', function (): void {
    // PID_MAX on Linux and macOS is far below this value, so the group cannot exist
    expect(devserverProcessGroupAlive(999_999_999))->toBeFalse();
});

it('returns a unique marker path in the temp directory that does not exist yet', function (): void {
    $first = devserverMarkerPath();
    $second = devserverMarkerPath();

    expect($first)->toStartWith(sys_get_temp_dir())
        ->and($first)->not->toBe($second)
        ->and(file_exists($first))->toBeFalse();
});

it('reads the PID a test process wrote to a marker file, or 0 until it is written', function (): void {
    $marker = devserverMarkerPath();

    expect(devserverMarkerPid($marker))->toBe(0);

    file_put_contents($marker, '');
    expect(devserverMarkerPid($marker))->toBe(0);

    file_put_contents($marker, '4242');
    expect(devserverMarkerPid($marker))->toBe(4242);

    unlink($marker);
});

it('counts an unreaped zombie as gone', function (): void {
    $proc = proc_open(['sh', '-c', 'read line'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $pid = proc_get_status($proc)['pid'];

    // Closing stdin ends the read, so the child exits. Nothing reaps it until proc_close().
    fclose($pipes[0]);

    $state = static fn (): string => trim((string) shell_exec('ps -o stat= -p ' . $pid));

    try {
        expect(devserverWaitUntil(fn (): bool => str_starts_with($state(), 'Z')))->toBeTrue(
            'child never became a zombie, ps says: ' . $state(),
        )
            ->and(posix_kill($pid, 0))->toBeTrue('a zombie still answers signal 0')
            ->and(devserverProcessGone($pid))->toBeTrue();
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
});

it('does not count a live process as gone', function (): void {
    $proc = proc_open(['sleep', '30'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $pid = proc_get_status($proc)['pid'];

    try {
        expect(devserverProcessGone($pid))->toBeFalse();
    } finally {
        proc_terminate($proc);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
});

it('counts a pid with no process as gone', function (): void {
    expect(devserverProcessGone(devserverDeadPid()))->toBeTrue();
});
