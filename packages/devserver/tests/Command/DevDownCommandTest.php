<?php

declare(strict_types=1);

use Marko\Core\Attributes\Command;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\DevServer\Command\DevDownCommand;
use Marko\DevServer\Detection\DockerDetector;
use Marko\DevServer\Process\PidFile;
use Marko\DevServer\Process\ProcessEntry;
use Marko\Testing\Fake\FakeConfigRepository;

function devDownTmpDir(): string
{
    $tmpDir = sys_get_temp_dir() . '/dev-down-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);

    return $tmpDir;
}

function devDownRemoveDir(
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
        is_dir($path) ? devDownRemoveDir($path) : unlink($path);
    }
    rmdir($dir);
}

/**
 * @param array<string, mixed> $config
 * @return array{command: DevDownCommand, pidFile: PidFile, tmpDir: string}
 */
function createDevDownCommand(
    array $config = [],
    ?string $tmpDir = null,
    ?PidFile $pidFile = null,
): array {
    $dir = $tmpDir ?? devDownTmpDir();

    $configDefaults = [
        'dev.docker' => false,
    ];
    $fakeConfig = new FakeConfigRepository(array_merge($configDefaults, $config));

    $dockerDetector = new DockerDetector($dir);
    $pidFile ??= new PidFile($dir);

    $command = new DevDownCommand(
        config: $fakeConfig,
        dockerDetector: $dockerDetector,
        pidFile: $pidFile,
    );

    return ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $dir];
}

it('has Command attribute with name dev:down and alias down', function (): void {
    $reflection = new ReflectionClass(DevDownCommand::class);
    $attributes = $reflection->getAttributes(Command::class);

    expect($attributes)->toHaveCount(1);

    $attr = $attributes[0]->newInstance();

    expect($attr->name)->toBe('dev:down')
        ->and($attr->aliases)->toContain('down');
});

it('reads process list from PID file', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand();
    $pidFile->write([
        new ProcessEntry('php', devserverDeadPid(), 'php -S localhost:8000 -t public/', 8000, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);

    $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->toContain('php');

    devDownRemoveDir($tmpDir);
});

it('stops processes recorded in PID file', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand();

    // A detached process leads its own group; posix_setsid() runs once PHP has booted
    $proc = proc_open(
        [PHP_BINARY, '-r', 'posix_setsid(); sleep(60);'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $pid = proc_get_status($proc)['pid'];
    expect(devserverWaitUntil(fn (): bool => posix_getpgid($pid) === $pid))->toBeTrue('process leads its group');

    $pidFile->write([
        new ProcessEntry('sleep', $pid, 'sleep 60', 0, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->toContain('Stopping sleep')
        ->and(devserverWaitUntil(fn (): bool => !proc_get_status($proc)['running']))->toBeTrue('process stopped');

    proc_close($proc);
    devDownRemoveDir($tmpDir);
});

it('still stops an orphaned process group whose leader has exited', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand();
    $script = 'posix_setsid(); if (pcntl_fork() === 0) { sleep(60); exit(0); } exit(0);';
    $proc = proc_open(
        [PHP_BINARY, '-r', $script],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $leaderPid = proc_get_status($proc)['pid'];

    // proc_get_status() reaps the leader, so its zombie never counts as a group member
    expect(devserverWaitUntil(fn (): bool => !proc_get_status($proc)['running']))->toBeTrue('leader exited')
        ->and($pidFile->isProcessGroupRunning($leaderPid))->toBeTrue('child still lives in the group');
    proc_close($proc);

    $pidFile->write([new ProcessEntry('npx', $leaderPid, 'npx vite', 0, date('c'))]);
    $command->execute(new Input([]), new Output(fopen('php://memory', 'r+')));

    expect(devserverWaitUntil(fn (): bool => !$pidFile->isProcessGroupRunning($leaderPid)))->toBeTrue(
        'group stopped',
    );

    devDownRemoveDir($tmpDir);
});

it('cleans up PID file after stopping', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand();
    $pidFile->write([
        new ProcessEntry('php', devserverDeadPid(), 'php -S localhost:8000 -t public/', 8000, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    expect($pidFile->read())->toBeEmpty();

    devDownRemoveDir($tmpDir);
});

it('outputs message when no services are running and no docker configured', function (): void {
    ['command' => $command, 'tmpDir' => $tmpDir] = createDevDownCommand();

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->toContain('No development services running.');

    devDownRemoveDir($tmpDir);
});

it('handles already-dead processes gracefully', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand();
    $pidFile->write([
        new ProcessEntry('php', devserverDeadPid(), 'php -S localhost:8000 -t public/', 8000, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);

    // Should not throw
    $exitCode = $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($exitCode)->toBe(0)
        ->and($content)->toContain('already stopped');

    devDownRemoveDir($tmpDir);
});

it('runs docker compose down using detector when compose file exists', function (): void {
    $tmpDir = devDownTmpDir();
    file_put_contents($tmpDir . '/compose.yaml', "version: '3'\nservices:\n  app:\n    image: nginx\n");

    ['command' => $command, 'pidFile' => $pidFile] = createDevDownCommand(
        config: ['dev.docker' => true],
        tmpDir: $tmpDir,
    );
    $pidFile->write([
        new ProcessEntry('docker', 0, 'docker compose -f compose.yaml up -d', 0, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->toContain('Stopping Docker: docker compose -f compose.yaml down');

    devDownRemoveDir($tmpDir);
});

it('does not execute a command string stored in the dev file', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand(
        config: ['dev.docker' => true],
    );
    $marker = $tmpDir . '/executed-' . bin2hex(random_bytes(6));
    // No compose file in tmpDir: the detector returns null, so only the stored command is left
    $pidFile->write([
        new ProcessEntry('docker', 0, "touch $marker && docker compose up -d", 0, date('c')),
    ]);

    $command->execute(new Input([]), new Output(fopen('php://memory', 'r+')));

    expect(file_exists($marker))->toBeFalse();

    devDownRemoveDir($tmpDir);
});

it('tells the user to stop docker themselves when no down command can be derived', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand(
        config: ['dev.docker' => true],
    );
    $pidFile->write([
        new ProcessEntry('docker', 0, "docker compose -f \e[31mcompose.yaml up -d", 0, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $command->execute(new Input([]), new Output($stream));
    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->toContain('Docker was started from the dev file')
        ->and($content)->toContain('docker compose -f [31mcompose.yaml up -d')
        ->and($content)->toContain('stop it yourself')
        ->and($content)->not->toContain("\e");

    devDownRemoveDir($tmpDir);
});

it('uses config string to derive docker down command', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand(
        config: ['dev.docker' => 'docker compose -f docker-compose.dev.yaml up'],
    );
    $pidFile->write([
        new ProcessEntry('docker', 0, 'docker compose -f docker-compose.dev.yaml up -d', 0, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->toContain('Stopping Docker: docker compose -f docker-compose.dev.yaml down');

    devDownRemoveDir($tmpDir);
});

it('stops docker via config detection even without PID file', function (): void {
    $tmpDir = devDownTmpDir();
    file_put_contents($tmpDir . '/compose.yaml', "version: '3'\nservices:\n  app:\n    image: nginx\n");

    ['command' => $command] = createDevDownCommand(
        config: ['dev.docker' => true],
        tmpDir: $tmpDir,
    );
    // No PID file written — simulates foreground mode or lost state

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->toContain('Stopping Docker: docker compose -f compose.yaml down')
        ->and($content)->not->toContain('No development services running.');

    devDownRemoveDir($tmpDir);
});

it('stops docker via config even when PID file has no docker entry', function (): void {
    $tmpDir = devDownTmpDir();
    file_put_contents($tmpDir . '/compose.yaml', "version: '3'\nservices:\n  app:\n    image: nginx\n");

    ['command' => $command, 'pidFile' => $pidFile] = createDevDownCommand(
        config: ['dev.docker' => true],
        tmpDir: $tmpDir,
    );
    // PID file has only PHP, not docker
    $pidFile->write([
        new ProcessEntry('php', devserverDeadPid(), 'php -S localhost:8000 -t public/', 8000, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->toContain('Stopping Docker: docker compose -f compose.yaml down');

    devDownRemoveDir($tmpDir);
});

it('kills entire process group when stopping a process', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand();

    // Start a parent process that spawns a child, both in their own process group.
    // The child writes its PID to a marker file once the fork has completed.
    $marker = devserverMarkerPath();
    $script = base64_encode(
        'posix_setsid(); $pid = pcntl_fork(); if ($pid === 0) { file_put_contents('
        . var_export($marker, true)
        . ', (string) getmypid()); sleep(60); exit(0); } sleep(60);',
    );
    // Array form execs PHP directly, so the reported PID is PHP's rather than a wrapper shell's
    $proc = proc_open(
        [PHP_BINARY, '-r', 'eval(base64_decode("' . $script . '"));'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $parentPid = proc_get_status($proc)['pid'];

    expect(devserverWaitUntil(fn (): bool => devserverMarkerPid($marker) > 0))->toBeTrue('child was forked');
    $childPid = devserverMarkerPid($marker);
    @unlink($marker);

    expect(posix_getpgid($childPid))->toBe($parentPid);

    $pidFile->write([
        new ProcessEntry('worker', $parentPid, 'sleep 60', 0, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    // proc_get_status() reaps the parent once it exits, so its zombie never keeps the group alive
    expect(devserverWaitUntil(fn (): bool => !proc_get_status($proc)['running']))->toBeTrue('parent exited')
        ->and(devserverWaitUntil(fn (): bool => !$pidFile->isProcessGroupRunning($parentPid)))->toBeTrue(
            'group exited',
        );

    proc_close($proc);
    devDownRemoveDir($tmpDir);
});

it('does not stop docker when config is false', function (): void {
    ['command' => $command, 'pidFile' => $pidFile, 'tmpDir' => $tmpDir] = createDevDownCommand(
        config: ['dev.docker' => false],
    );
    $pidFile->write([
        new ProcessEntry('php', devserverDeadPid(), 'php -S localhost:8000 -t public/', 8000, date('c')),
    ]);

    $stream = fopen('php://memory', 'r+');
    $output = new Output($stream);
    $command->execute(new Input([]), $output);

    rewind($stream);
    $content = stream_get_contents($stream);

    expect($content)->not->toContain('Docker');

    devDownRemoveDir($tmpDir);
});

it('does not signal a stored pid of one or less', function (int $storedPid): void {
    $tmpDir = devDownTmpDir();
    $recorder = new RecordingPidFile($tmpDir, processAlive: true, groupLeader: $storedPid, groupAlive: true);

    $recorder->killProcessGroup($storedPid);

    ['command' => $command] = createDevDownCommand(tmpDir: $tmpDir, pidFile: $recorder);
    $recorder->write([new ProcessEntry('php', $storedPid, 'php -S localhost:8000', 8000, date('c'))]);
    $command->execute(new Input([]), new Output(fopen('php://memory', 'r+')));

    expect($recorder->delivered())->toBeEmpty()
        ->and($recorder->isRunning($storedPid))->toBeFalse();

    devDownRemoveDir($tmpDir);
})->with([0, 1, -1]);

it('reports a stored pid of one or less as invalid', function (): void {
    $tmpDir = devDownTmpDir();
    $recorder = new RecordingPidFile($tmpDir, processAlive: true, groupLeader: 1, groupAlive: true);
    ['command' => $command] = createDevDownCommand(tmpDir: $tmpDir, pidFile: $recorder);
    $recorder->write([new ProcessEntry('php', 1, 'php -S localhost:8000', 8000, date('c'))]);

    $stream = fopen('php://memory', 'r+');
    $command->execute(new Input([]), new Output($stream));
    rewind($stream);

    expect(stream_get_contents($stream))->toContain('invalid PID 1');

    devDownRemoveDir($tmpDir);
});

it('does not signal a running pid that is not its own process group leader', function (): void {
    $tmpDir = devDownTmpDir();
    $recorder = new RecordingPidFile($tmpDir, processAlive: true, groupLeader: 4000, groupAlive: true);

    $recorder->killProcessGroup(4242);

    ['command' => $command] = createDevDownCommand(tmpDir: $tmpDir, pidFile: $recorder);
    $recorder->write([new ProcessEntry('php', 4242, 'php -S localhost:8000', 8000, date('c'))]);
    $command->execute(new Input([]), new Output(fopen('php://memory', 'r+')));

    expect($recorder->delivered())->toBeEmpty();

    devDownRemoveDir($tmpDir);
});

it('reports and removes a stale entry instead of signalling it', function (): void {
    $tmpDir = devDownTmpDir();
    $recorder = new RecordingPidFile($tmpDir, processAlive: true, groupLeader: 4000, groupAlive: true);
    ['command' => $command] = createDevDownCommand(tmpDir: $tmpDir, pidFile: $recorder);
    $recorder->write([new ProcessEntry('php', 4242, 'php -S localhost:8000', 8000, date('c'))]);

    $stream = fopen('php://memory', 'r+');
    $exitCode = $command->execute(new Input([]), new Output($stream));
    rewind($stream);
    $content = stream_get_contents($stream);

    expect($exitCode)->toBe(0)
        ->and($content)->toContain('stale')
        ->and($content)->not->toContain('Stopping php')
        ->and($recorder->delivered())->toBeEmpty()
        ->and($recorder->read())->toBeEmpty();

    devDownRemoveDir($tmpDir);
});
