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

it('gives every worker token a slice inside 20000-29999, below the ephemeral range', function (): void {
    foreach (['1', '7', '99', '100', '12345', 'worker-a', ''] as $token) {
        [$first, $last] = devserverPortSlice($token);

        expect($first)->toBeGreaterThanOrEqual(20000)
            ->and($last)->toBeLessThanOrEqual(29999)->toBeGreaterThan($first);
    }
});

it('gives different worker tokens slices that do not overlap', function (): void {
    $slices = array_map(devserverPortSlice(...), array_map(strval(...), range(1, 100)));
    $firsts = array_column($slices, 0);

    expect(array_unique($firsts))->toHaveCount(100)
        ->and(devserverPortSlice('3')[1])->toBeLessThan(devserverPortSlice('4')[0])
        ->and(devserverPortSlice('1')[0])->toBe(devserverPortSlice('101')[0]);
});

it('returns a free port inside the given slice', function (): void {
    [$first, $last] = devserverPortSlice((string) getenv('TEST_TOKEN'));
    $cursor = $first;

    $port = devserverFreePortIn('127.0.0.1', $first, $last, $cursor);

    expect($port)->toBeGreaterThanOrEqual($first)->toBeLessThanOrEqual($last)
        ->and($cursor)->toBe($port + 1);
});

it('returns a different port on each consecutive call', function (): void {
    [$first, $last] = devserverPortSlice((string) getenv('TEST_TOKEN'));
    $cursor = $first;

    $ports = [
        devserverFreePortIn('127.0.0.1', $first, $last, $cursor),
        devserverFreePortIn('127.0.0.1', $first, $last, $cursor),
        devserverFreePortIn('127.0.0.1', $first, $last, $cursor),
    ];

    expect(array_unique($ports))->toHaveCount(3);
});

it('skips a port that is already bound and returns the next free one', function (): void {
    [$taken, $held] = devserverListen();
    $last = min($held + 20, 65535);
    $cursor = $held;

    try {
        $port = devserverFreePortIn('127.0.0.1', $held, $last, $cursor);

        expect($port)->toBeGreaterThan($held)->toBeLessThanOrEqual($last);
    } finally {
        fclose($taken);
    }
});

it('wraps around to the start of the slice after the last port', function (): void {
    [$taken, $held] = devserverListen();
    $first = $held - 20;
    $cursor = $held;

    try {
        $port = devserverFreePortIn('127.0.0.1', $first, $held, $cursor);

        expect($port)->toBeGreaterThanOrEqual($first)->toBeLessThan($held);
    } finally {
        fclose($taken);
    }
});

it('throws when every port in the slice is taken', function (): void {
    [$taken, $held] = devserverListen();
    $cursor = $held;

    try {
        expect(fn () => devserverFreePortIn('127.0.0.1', $held, $held, $cursor))
            ->toThrow(RuntimeException::class, "$held-$held");
    } finally {
        fclose($taken);
    }
});

it('finds a free port on the IPv6 loopback', function (): void {
    if (!devserverHasIpv6Loopback()) {
        $this->markTestSkipped('No IPv6 loopback on this machine');
    }

    [$first, $last] = devserverPortSlice((string) getenv('TEST_TOKEN'));
    $cursor = $first;

    $port = devserverFreePortIn('[::1]', $first, $last, $cursor);

    expect($port)->toBeGreaterThanOrEqual($first)->toBeLessThanOrEqual($last);
});

it("returns a port from the current worker's slice from devserverFreePort", function (): void {
    [$first, $last] = devserverPortSlice((string) (getenv('TEST_TOKEN') ?: getmypid()));

    $ports = [devserverFreePort(), devserverFreePort()];

    expect($ports[0])->toBeGreaterThanOrEqual($first)->toBeLessThanOrEqual($last)
        ->and($ports[1])->toBeGreaterThanOrEqual($first)->toBeLessThanOrEqual($last)
        ->not->toBe($ports[0]);
});
