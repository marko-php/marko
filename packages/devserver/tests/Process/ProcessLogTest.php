<?php

declare(strict_types=1);

use Marko\DevServer\Exceptions\DevServerException;
use Marko\DevServer\Process\ProcessLog;

it('names the log after the process and keeps it inside the directory', function (string $name, string $file): void {
    $log = ProcessLog::in('/var/app/.marko/logs', $name);

    expect($log->path)->toBe("/var/app/.marko/logs/$file")
        ->and(dirname($log->path))->toBe('/var/app/.marko/logs');
})->with([
    'plain name' => ['php', 'php.log'],
    'space' => ['queue worker', 'queue%20worker.log'],
    'parent directory' => ['../evil', '..%2Fevil.log'],
    'slash' => ['a/b', 'a%2Fb.log'],
]);

/**
 * A temp file holding the given contents, unique to this test run.
 */
function devserverLogWith(
    string $contents,
): ProcessLog {
    $path = sys_get_temp_dir() . '/marko-devserver-log-' . bin2hex(random_bytes(8)) . '.log';
    file_put_contents($path, $contents);

    return new ProcessLog($path);
}

it('returns the last lines of a log', function (): void {
    $few = devserverLogWith("one\ntwo\nthree\n");
    $many = devserverLogWith(implode("\n", range(1, 30)) . "\n");
    // 2000 lines of 11 characters are far over 8 KB, so the read starts in the middle of a line
    $large = devserverLogWith(
        implode("\n", array_map(fn (int $n): string => sprintf('line-%05d', $n), range(1, 2000))) . "\n",
    );
    $empty = devserverLogWith('');
    $missing = new ProcessLog(
        sys_get_temp_dir() . '/marko-devserver-log-missing-' . bin2hex(random_bytes(8)) . '.log',
    );

    try {
        expect($few->tail())->toBe(['one', 'two', 'three'])
            ->and($many->tail(3))->toBe(['28', '29', '30'])
            ->and($large->tail(2))->toBe(['line-01999', 'line-02000'])
            // The last 8192 of 22000 bytes start inside line 1256, which is dropped as incomplete
            ->and(count($large->tail(10_000)))->toBe(744)
            ->and($large->tail(10_000)[0])->toBe('line-01257')
            ->and($missing->tail())->toBeEmpty()
            ->and($empty->tail())->toBeEmpty();
    } finally {
        unlink($empty->path);
        unlink($few->path);
        unlink($many->path);
        unlink($large->path);
    }
});

it('throws when the log cannot be prepared', function (): void {
    $blocker = sys_get_temp_dir() . '/marko-devserver-log-blocker-' . bin2hex(random_bytes(8));
    file_put_contents($blocker, 'a file where the log directory should be');
    $log = ProcessLog::in("$blocker/logs", 'php');

    try {
        $log->prepare();
        $thrown = null;
    } catch (DevServerException $exception) {
        $thrown = $exception;
    } finally {
        unlink($blocker);
    }

    expect($thrown)->toBeInstanceOf(DevServerException::class)
        ->and($thrown->getMessage())->toContain("$blocker/logs")
        ->and($thrown->getMessage())->toContain('Not a directory')
        ->and($thrown->getSuggestion())->not->toBeEmpty();
});

it('removes escape sequences and control characters from log lines', function (): void {
    $directory = sys_get_temp_dir() . '/process-log-test-' . bin2hex(random_bytes(6));
    $log = ProcessLog::in($directory, 'app');
    $log->prepare();
    file_put_contents($log->path, implode("\n", [
        "\e[31mred\e[0m text",
        "clear\e[2J\e[Hscreen",
        "title\e]0;owned\x07 set",
        "title\e]0;owned\e\\ again",
        "bell\x07 and backspace\x08 and nul\x00 and csi\xC2\x9B31m",
        "windows line\r",
        "kept\ttab",
        "lone escape\e",
    ]) . "\n");

    try {
        expect($log->tail())->toBe([
            'red text',
            'clearscreen',
            'title set',
            'title again',
            'bell and backspace and nul and csi',
            'windows line',
            "kept\ttab",
            'lone escape',
        ]);
    } finally {
        unlink($log->path);
        rmdir($directory);
    }
});

it('returns no lines for a log that cannot be read', function (): void {
    if (posix_geteuid() === 0) {
        $this->markTestSkipped('root can read any file');
    }

    $directory = sys_get_temp_dir() . '/process-log-test-' . bin2hex(random_bytes(6));
    $log = ProcessLog::in($directory, 'app');
    $log->prepare();
    file_put_contents($log->path, "secret\n");
    chmod($log->path, 0000);

    try {
        expect($log->tail())->toBe([]);
    } finally {
        chmod($log->path, 0644);
        unlink($log->path);
        rmdir($directory);
    }
});
