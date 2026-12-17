<?php

declare(strict_types=1);

use Marko\DevServer\Process\PidFile;
use Marko\DevServer\Process\ProcessEntry;

function removeDir(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $file) {
        if (
            $file === '.'
            || $file === '..'
        ) {
            continue;
        }
        $path = $dir . '/' . $file;
        is_dir($path) ? removeDir($path) : unlink($path);
    }
    rmdir($dir);
}

it('writes process entries to JSON file', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir . '/.marko', 0755, true);
    $pidFile = new PidFile($tmpDir);

    $entry = new ProcessEntry(
        name: 'php',
        pid: 1234,
        command: 'php -S localhost:8000',
        port: 8000,
        startedAt: '2026-02-25T00:00:00+00:00',
    );

    $pidFile->write([$entry]);

    $filePath = $tmpDir . '/.marko/dev.json';
    expect(file_exists($filePath))->toBeTrue();

    $data = json_decode(file_get_contents($filePath), true);
    expect($data['processes'])->toHaveCount(1)
        ->and($data['processes'][0]['name'])->toBe('php')
        ->and($data['processes'][0]['pid'])->toBe(1234)
        ->and($data['processes'][0]['command'])->toBe('php -S localhost:8000')
        ->and($data['processes'][0]['port'])->toBe(8000)
        ->and($data['processes'][0]['startedAt'])->toBe('2026-02-25T00:00:00+00:00');

    removeDir($tmpDir);
});

it('creates .marko directory if it does not exist', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    // Do NOT create .marko directory - test that PidFile creates it
    $pidFile = new PidFile($tmpDir);

    $entry = new ProcessEntry(
        name: 'php',
        pid: 1234,
        command: 'php -S localhost:8000',
        port: 8000,
        startedAt: '2026-02-25T00:00:00+00:00',
    );

    $pidFile->write([$entry]);

    expect(is_dir($tmpDir . '/.marko'))->toBeTrue()
        ->and(file_exists($tmpDir . '/.marko/dev.json'))->toBeTrue();

    removeDir($tmpDir);
});

it('stores process name, pid, command, port, and start time', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    $pidFile = new PidFile($tmpDir);

    $entry = new ProcessEntry(
        name: 'vite',
        pid: 5678,
        command: 'npm run dev',
        port: 5173,
        startedAt: '2026-02-25T12:30:00+00:00',
    );

    $pidFile->write([$entry]);
    $entries = $pidFile->read();

    expect($entries[0]->name)->toBe('vite')
        ->and($entries[0]->pid)->toBe(5678)
        ->and($entries[0]->command)->toBe('npm run dev')
        ->and($entries[0]->port)->toBe(5173)
        ->and($entries[0]->startedAt)->toBe('2026-02-25T12:30:00+00:00');

    removeDir($tmpDir);
});

it('checks if a process is still running', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    $pidFile = new PidFile($tmpDir);

    $currentPid = getmypid();
    expect($pidFile->isRunning($currentPid))->toBeTrue()
        ->and($pidFile->isRunning(PHP_INT_MAX))->toBeFalse();

    removeDir($tmpDir);
});

it('removes the PID file via clear method', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    $pidFile = new PidFile($tmpDir);

    $entry = new ProcessEntry(
        name: 'php',
        pid: 1234,
        command: 'php -S localhost:8000',
        port: 8000,
        startedAt: '2026-02-25T00:00:00+00:00',
    );

    $pidFile->write([$entry]);
    expect(file_exists($tmpDir . '/.marko/dev.json'))->toBeTrue();

    $pidFile->clear();
    expect(file_exists($tmpDir . '/.marko/dev.json'))->toBeFalse();

    removeDir($tmpDir);
});

it('detects a process group as running when parent died but child lives', function (): void {
    if (
        !function_exists('pcntl_fork')
        || !function_exists('posix_setsid')
    ) {
        test()->markTestSkipped('pcntl and posix are required to build a detached process group');
    }

    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    $pidFile = new PidFile($tmpDir);

    // Start a process in its own session/group, which spawns a child and exits
    $php = PHP_BINARY;
    $script = <<<'PHP'
        posix_setsid();
        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child: sleep so it stays alive
            sleep(60);
            exit(0);
        }
        // Parent: exit immediately, leaving child alive in the same process group
        exit(0);
    PHP;
    $encoded = base64_encode($script);
    // Array form execs directly. A string command goes through /bin/sh, so the reported pid
    // would be the shell's rather than PHP's — macOS sh execs in place and hides that, dash
    // does not, and posix_setsid() then builds the group under a pid the assertions never see.
    $proc = proc_open(
        [$php, '-r', 'eval(base64_decode("' . $encoded . '"));'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $parentPid = proc_get_status($proc)['pid'];

    // The parent exits right after forking, so once it has exited the child exists.
    // proc_get_status() reaps the parent, so it is not counted as a zombie group member.
    expect(devserverWaitUntil(fn (): bool => !proc_get_status($proc)['running']))->toBeTrue('parent exited');
    proc_close($proc);

    // Parent is dead, but child is still alive in the same process group
    // isRunning now checks both individual PID and process group
    expect(posix_kill($parentPid, 0))->toBeFalse('parent is gone')
        ->and($pidFile->isProcessGroupRunning($parentPid))->toBeTrue('process group has alive members')
        ->and($pidFile->isRunning($parentPid))->toBeTrue('isRunning detects group members');

    // Clean up: kill the process group and wait for it to go
    posix_kill(-$parentPid, SIGKILL);
    expect(devserverWaitUntil(fn (): bool => !$pidFile->isProcessGroupRunning($parentPid)))->toBeTrue();
    removeDir($tmpDir);
});

it('returns empty array when file does not exist', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    $pidFile = new PidFile($tmpDir);

    $entries = $pidFile->read();

    expect($entries)->toBeEmpty();

    removeDir($tmpDir);
});

it('reads process entries from JSON file', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir . '/.marko', 0755, true);
    $pidFile = new PidFile($tmpDir);

    $entry = new ProcessEntry(
        name: 'php',
        pid: 1234,
        command: 'php -S localhost:8000',
        port: 8000,
        startedAt: '2026-02-25T00:00:00+00:00',
    );

    $pidFile->write([$entry]);
    $entries = $pidFile->read();

    expect($entries)->toHaveCount(1)
        ->and($entries[0])->toBeInstanceOf(ProcessEntry::class)
        ->and($entries[0]->name)->toBe('php')
        ->and($entries[0]->pid)->toBe(1234)
        ->and($entries[0]->command)->toBe('php -S localhost:8000')
        ->and($entries[0]->port)->toBe(8000)
        ->and($entries[0]->startedAt)->toBe('2026-02-25T00:00:00+00:00');

    removeDir($tmpDir);
});

it('stores and reads the host of a process entry', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    $pidFile = new PidFile($tmpDir);

    $pidFile->write([
        new ProcessEntry('php', 1234, 'php -S [::1]:8000', 8000, '2026-02-25T12:30:00+00:00', '::1'),
        new ProcessEntry('vite', 5678, 'npm run dev', 0, '2026-02-25T12:30:00+00:00'),
    ]);
    $entries = $pidFile->read();

    expect($entries[0]->host)->toBe('::1')
        ->and($entries[1]->host)->toBeNull();

    removeDir($tmpDir);
});

it('reads entries written without a host', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir . '/.marko', 0755, true);
    file_put_contents($tmpDir . '/.marko/dev.json', json_encode(['processes' => [[
        'name' => 'php',
        'pid' => 1234,
        'command' => 'php -S localhost:8000',
        'port' => 8000,
        'startedAt' => '2026-02-25T12:30:00+00:00',
    ]]]));

    $entries = new PidFile($tmpDir)->read();

    expect($entries[0]->name)->toBe('php')
        ->and($entries[0]->host)->toBeNull();

    removeDir($tmpDir);
});

it('sends process signals through the PidFile signal seam', function (): void {
    $proc = proc_open(['sleep', '60'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $childPid = proc_get_status($proc)['pid'];

    try {
        $pidFile = new RecordingPidFile(sys_get_temp_dir(), processAlive: true, groupLeader: $childPid);

        $pidFile->killProcessGroup($childPid);

        expect($pidFile->delivered())->toContain([-$childPid, 15]);
    } finally {
        proc_terminate($proc, 9);
        proc_close($proc);
    }
});

it('stores and reads the log path of a process', function (): void {
    $tmpDir = sys_get_temp_dir() . '/pid-file-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);
    $pidFile = new PidFile($tmpDir);

    $pidFile->write([
        new ProcessEntry(
            'php',
            1234,
            'php -S localhost:8000',
            8000,
            '2026-02-25T12:30:00+00:00',
            log: '/app/.marko/logs/php.log',
        ),
        new ProcessEntry('vite', 5678, 'npm run dev', 0, '2026-02-25T12:30:00+00:00'),
    ]);
    $entries = $pidFile->read();

    expect($entries[0]->log)->toBe('/app/.marko/logs/php.log')
        ->and($entries[1]->log)->toBeNull();

    file_put_contents($tmpDir . '/.marko/dev.json', json_encode(['processes' => [[
        'name' => 'php',
        'pid' => 1234,
        'command' => 'php -S localhost:8000',
        'port' => 8000,
        'startedAt' => '2026-02-25T12:30:00+00:00',
    ]]]));

    expect($pidFile->read()[0]->log)->toBeNull();

    removeDir($tmpDir);
});
