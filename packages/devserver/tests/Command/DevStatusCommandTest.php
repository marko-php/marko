<?php

declare(strict_types=1);

use Marko\Core\Attributes\Command;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\DevServer\Command\DevStatusCommand;
use Marko\DevServer\Process\PidFile;
use Marko\DevServer\Process\ProcessEntry;
use Marko\DevServer\Process\ProcessLog;
use Marko\DevServer\Process\ProcessManager;

/**
 * Helper to create a temp dir for dev:status tests.
 */
function devStatusTmpDir(): string
{
    $tmpDir = sys_get_temp_dir() . '/dev-status-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);

    return $tmpDir;
}

/**
 * Recursively remove a directory.
 */
function devStatusRemoveDir(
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
        is_dir($path) ? devStatusRemoveDir($path) : unlink($path);
    }
    rmdir($dir);
}

/**
 * Execute DevStatusCommand and return output as string.
 *
 * @param resource $stream
 */
function devStatusExecute(
    DevStatusCommand $command,
    mixed &$stream,
): string {
    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);
    rewind($stream);

    return stream_get_contents($stream);
}

it('has Command attribute with name dev:status', function (): void {
    $reflection = new ReflectionClass(DevStatusCommand::class);
    $attributes = $reflection->getAttributes(Command::class);

    expect($attributes)->toHaveCount(1)
        ->and($attributes[0]->newInstance()->name)->toBe('dev:status');
});

it('reads process list from PID file', function (): void {
    $tmpDir = devStatusTmpDir();
    $pidFile = new PidFile($tmpDir);
    $pidFile->write([
        new ProcessEntry('php', getmypid(), 'php -S localhost:8000', 8000, '2026-02-25T10:00:00+00:00'),
    ]);

    $command = new DevStatusCommand($pidFile);
    $result = devStatusExecute($command, $stream);

    expect($result)->toContain('php');

    devStatusRemoveDir($tmpDir);
});

it('displays process name, PID, status, and port', function (): void {
    $tmpDir = devStatusTmpDir();
    $pidFile = new PidFile($tmpDir);
    $pidFile->write([
        new ProcessEntry('php', getmypid(), 'php -S localhost:8000', 8000, '2026-02-25T10:00:00+00:00'),
    ]);

    $command = new DevStatusCommand($pidFile);
    $result = devStatusExecute($command, $stream);

    expect($result)->toContain('php')
        ->and($result)->toContain((string) getmypid())
        ->and($result)->toContain('8000');

    devStatusRemoveDir($tmpDir);
});

it('shows running status for alive processes', function (): void {
    $tmpDir = devStatusTmpDir();
    $pidFile = new PidFile($tmpDir);
    $pidFile->write([
        new ProcessEntry('php', getmypid(), 'php -S localhost:8000', 8000, '2026-02-25T10:00:00+00:00'),
    ]);

    $command = new DevStatusCommand($pidFile);
    $result = devStatusExecute($command, $stream);

    expect($result)->toContain('running');

    devStatusRemoveDir($tmpDir);
});

it('shows stopped status for dead processes', function (): void {
    $tmpDir = devStatusTmpDir();
    $pidFile = new PidFile($tmpDir);
    $pidFile->write([
        new ProcessEntry('php', 99999, 'php -S localhost:8000', 8000, '2026-02-25T10:00:00+00:00'),
    ]);

    $command = new DevStatusCommand($pidFile);
    $result = devStatusExecute($command, $stream);

    expect($result)->toContain('stopped');

    devStatusRemoveDir($tmpDir);
});

it('outputs message when no services are running', function (): void {
    $tmpDir = devStatusTmpDir();
    $pidFile = new PidFile($tmpDir);
    // Write no entries (empty PID file scenario - just don't write anything)

    $command = new DevStatusCommand($pidFile);
    $result = devStatusExecute($command, $stream);

    expect($result)->toContain('No development services running.');

    devStatusRemoveDir($tmpDir);
});

it('shows the log path of a running process', function (): void {
    $tmpDir = devStatusTmpDir();
    $pidFile = new PidFile($tmpDir);
    $pidFile->write([
        new ProcessEntry(
            'php',
            getmypid(),
            'php -S localhost:8000',
            8000,
            '2026-02-25T10:00:00+00:00',
            log: $tmpDir . '/.marko/logs/php.log',
        ),
    ]);

    $result = devStatusExecute(new DevStatusCommand($pidFile), $stream);

    expect($result)->toContain("php: $tmpDir/.marko/logs/php.log\n")
        ->and($result)->not->toContain('exited')
        ->and($result)->not->toContain('exit code');

    devStatusRemoveDir($tmpDir);
});

it('shows the exit code, log path and last lines of a process that stopped after the probe window', function (): void {
    $tmpDir = devStatusTmpDir();
    $manager = new ProcessManager(
        new Output(fopen('php://memory', 'r+')),
        startProbeSeconds: 0.2,
        logDirectory: $tmpDir . '/.marko/logs',
    );
    $pid = 0;

    try {
        $pid = $manager->startDetached(
            'frontend',
            'for i in 1 2 3 4 5 6 7 8 9 10 11 12; do echo "line $i"; done; sleep 1; exit 1',
        );
        $log = new ProcessLog((string) $manager->getLogPath('frontend'));
        $pidFile = new PidFile($tmpDir);
        $pidFile->write([
            new ProcessEntry('frontend', $pid, 'npm run dev', 0, '2026-02-25T10:00:00+00:00', log: $log->path),
        ]);

        expect(devserverWaitUntil(fn (): bool => $log->exitCode() === 1, 30.0))->toBeTrue()
            ->and(devserverWaitUntil(fn (): bool => !$pidFile->isRunning($pid), 30.0))->toBeTrue();

        $result = devStatusExecute(new DevStatusCommand($pidFile), $stream);
    } finally {
        if ($pid > 1) {
            devserverStopDetached($pid);
        }
        devStatusRemoveDir($tmpDir);
    }

    expect($result)->toContain('stopped')
        ->and($result)->toContain("frontend: $tmpDir/.marko/logs/frontend.log (exited with code 1)\n")
        ->and($result)->toContain("    line 3\n    line 4\n")
        ->and($result)->toContain("    line 12\n")
        ->and($result)->not->toContain('line 2' . "\n");
});

it('says when the exit code of a stopped process is unknown', function (): void {
    $tmpDir = devStatusTmpDir();
    $log = ProcessLog::in($tmpDir . '/.marko/logs', 'queue');
    $log->prepare();
    file_put_contents($log->path, "killed mid-work\n");
    $pidFile = new PidFile($tmpDir);
    $pidFile->write([
        new ProcessEntry('queue', 0, 'php marko queue:work', 0, '2026-02-25T10:00:00+00:00', log: $log->path),
    ]);

    $result = devStatusExecute(new DevStatusCommand($pidFile), $stream);

    expect($result)->toContain("queue: $log->path (exit code unknown)\n    killed mid-work\n")
        ->and($result)->not->toContain('exited with code');

    devStatusRemoveDir($tmpDir);
});
