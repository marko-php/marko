<?php

declare(strict_types=1);

use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\Core\Path\ProjectPaths;
use Marko\Log\Command\ClearCommand;
use Marko\Log\Config\LogConfig;
use Marko\Log\Exceptions\InsecureLogPathException;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * @param list<string> $args
 */
function runLogClearCommand(
    string $logPath,
    array $args,
    ?FakeClock $clock = null,
    int $maxFiles = 7,
): string {
    $command = new ClearCommand(new LogConfig(new FakeConfigRepository([
        'log.path' => $logPath,
        'log.max_files' => $maxFiles,
    ]), new ProjectPaths('/project')), $clock ?? new FakeClock());
    $stream = fopen('php://memory', 'r+');

    $command->execute(new Input($args), new Output($stream));

    rewind($stream);
    $written = stream_get_contents($stream);
    fclose($stream);

    return $written;
}

beforeEach(function (): void {
    $this->logPath = sys_get_temp_dir() . '/marko_log_clear_' . bin2hex(random_bytes(8));
    mkdir($this->logPath, 0755, true);
});

afterEach(function (): void {
    rmdir($this->logPath);
});

it('defaults the retention days to the max_files config', function (): void {
    $written = runLogClearCommand($this->logPath, ['marko', 'log:clear']);

    expect($written)->toContain('older than 7 days');
});

it('accepts the days option with an equals sign', function (): void {
    $written = runLogClearCommand($this->logPath, ['marko', 'log:clear', '--days=3']);

    expect($written)->toContain('older than 3 days');
});

it('accepts the days option as a separate value', function (): void {
    $written = runLogClearCommand($this->logPath, ['marko', 'log:clear', '--days', '3']);

    expect($written)->toContain('older than 3 days');
});

it('deletes only files older than the cutoff on the injected clock', function (): void {
    $clock = new FakeClock('2026-01-21 12:00:00 UTC');
    $now = $clock->now()->getTimestamp();
    $old = $this->logPath . '/app-old.log';
    $boundary = $this->logPath . '/app-boundary.log';
    $recent = $this->logPath . '/app-recent.log';
    touch($old, $now - 3 * 86400 - 1);
    touch($boundary, $now - 3 * 86400);
    touch($recent, $now - 86400);

    $written = runLogClearCommand($this->logPath, ['marko', 'log:clear', '--days=3'], $clock);

    $remaining = array_map(basename(...), glob($this->logPath . '/*.log'));
    array_map(unlink(...), glob($this->logPath . '/*.log'));

    expect($written)->toContain('Deleted 1 log file(s)')
        ->and($remaining)->toEqualCanonicalizing(['app-boundary.log', 'app-recent.log']);
});

it('reports a file it cannot delete and clears the others', function (): void {
    $clock = new FakeClock('2026-01-21 12:00:00 UTC');
    $expiredAt = $clock->now()->getTimestamp() - 30 * 86400;
    $blocker = $this->logPath . '/app-blocked.log';
    $old = $this->logPath . '/app-old.log';
    mkdir($blocker);
    touch($blocker, $expiredAt);
    touch($old, $expiredAt);
    $command = new ClearCommand(new LogConfig(new FakeConfigRepository([
        'log.path' => $this->logPath,
        'log.max_files' => 7,
    ]), new ProjectPaths('/project')), $clock);
    $stream = fopen('php://memory', 'r+');
    $raised = [];
    set_error_handler(function (int $errno, string $message) use (&$raised): bool {
        $raised[] = $message;

        return true;
    });

    try {
        $exitCode = $command->execute(new Input(['marko', 'log:clear']), new Output($stream));
    } finally {
        restore_error_handler();
    }

    rewind($stream);
    $written = stream_get_contents($stream);
    fclose($stream);
    $oldRemains = file_exists($old);
    rmdir($blocker);

    expect($exitCode)->toBe(1)
        ->and($written)->toMatch(
            '/Could not delete a log file\. Path: ' . preg_quote($blocker, '/') . ', Reason: \S+/',
        )
        ->toContain('Deleted 1 log file(s)')
        ->and($oldRemains)->toBeFalse()
        ->and($raised)->toBeEmpty();
});

it('clears log files from the resolved log directory', function (): void {
    $clock = new FakeClock('2026-01-21 12:00:00 UTC');
    $project = sys_get_temp_dir() . '/marko_log_clear_project_' . bin2hex(random_bytes(8));
    mkdir($project . '/storage/logs', 0755, true);
    $old = $project . '/storage/logs/app-old.log';
    touch($old, $clock->now()->getTimestamp() - 30 * 86400);
    $command = new ClearCommand(new LogConfig(new FakeConfigRepository([
        'log.path' => 'storage/logs',
        'log.max_files' => 7,
    ]), new ProjectPaths($project)), $clock);
    $stream = fopen('php://memory', 'r+');

    $command->execute(new Input(['marko', 'log:clear']), new Output($stream));
    fclose($stream);

    $remains = file_exists($old);
    if ($remains) {
        unlink($old);
    }
    rmdir($project . '/storage/logs');
    rmdir($project . '/storage');
    rmdir($project);

    expect($remains)->toBeFalse();
});

it('fails log:clear loudly when the log path is inside the public directory', function (): void {
    expect(fn () => runLogClearCommand('public/logs', ['marko', 'log:clear']))
        ->toThrow(InsecureLogPathException::class);
});

it('keeps every log file when max_files is 0', function (): void {
    $clock = new FakeClock('2026-01-21 12:00:00 UTC');
    $old = $this->logPath . '/app-old.log';
    touch($old, $clock->now()->getTimestamp() - 400 * 86400);

    $written = runLogClearCommand($this->logPath, ['marko', 'log:clear'], $clock, maxFiles: 0);

    $remains = file_exists($old);
    array_map(unlink(?), glob($this->logPath . '/*.log'));

    expect($remains)->toBeTrue()
        ->and($written)->toContain('Nothing deleted')
        ->toContain('log.max_files is 0')
        ->toContain('--days');
});

it('clears by the days option when max_files is 0', function (): void {
    $clock = new FakeClock('2026-01-21 12:00:00 UTC');
    $old = $this->logPath . '/app-old.log';
    $recent = $this->logPath . '/app-recent.log';
    touch($old, $clock->now()->getTimestamp() - 5 * 86400);
    touch($recent, $clock->now()->getTimestamp() - 86400);

    $written = runLogClearCommand($this->logPath, ['marko', 'log:clear', '--days=3'], $clock, maxFiles: 0);

    $remaining = array_map(basename(?), glob($this->logPath . '/*.log'));
    array_map(unlink(?), glob($this->logPath . '/*.log'));

    expect($written)->toContain('Deleted 1 log file(s)')
        ->and($remaining)->toBe(['app-recent.log']);
});
