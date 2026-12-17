<?php

declare(strict_types=1);

use Marko\Core\Exceptions\MarkoException;
use Marko\Process\Exceptions\ProcessException;
use Marko\Process\Exceptions\ProcessFailedException;
use Marko\Process\ProcessResult;

it(
    'is successful only with exit code 0 and no timeout',
    function (int $exitCode, bool $timedOut, bool $expected): void {
        expect((new ProcessResult(exitCode: $exitCode, timedOut: $timedOut))->successful())->toBe($expected);
    },
)->with([
    'exit 0' => [0, false, true],
    'exit 1' => [1, false, false],
    'exit 128' => [128, false, false],
    'exit 0 but timed out' => [0, true, false],
    'exit 143 and timed out' => [143, true, false],
]);

it('returns itself from throwIfFailed() when successful', function (): void {
    $result = new ProcessResult(stdout: 'main');

    expect($result->throwIfFailed())->toBe($result);
});

it('throws ProcessFailedException with the command, the exit code and the end of stderr', function (): void {
    $result = new ProcessResult(
        exitCode: 128,
        stdout: 'ignored',
        stderr: "fatal: unable to access remote\n",
        command: ['git', 'push', 'origin', 'main'],
    );

    try {
        $result->throwIfFailed();
        $this->fail('Expected a ProcessFailedException.');
    } catch (ProcessFailedException $exception) {
        expect($exception->getMessage())->toStartWith('Command "git push origin main" failed with exit code 128.')
            ->toContain('fatal: unable to access remote')
            ->not->toContain('ignored')
            ->and($exception->result)->toBe($result)
            ->and($exception)->toBeInstanceOf(ProcessException::class)
            ->toBeInstanceOf(MarkoException::class);
    }
});

it('shows the end of stdout when stderr is empty', function (): void {
    $result = new ProcessResult(exitCode: 1, stdout: "3 tests failed\n", command: ['composer', 'test']);

    expect(fn () => $result->throwIfFailed())->toThrow(
        ProcessFailedException::class,
        "Command \"composer test\" failed with exit code 1.\n3 tests failed",
    );
});

it('keeps only the end of a long output', function (): void {
    // 3001 bytes: a cut at 2000 bytes from the end lands inside the second byte of an "é".
    $stderr = 'START' . str_repeat('é', 1500) . 'END';
    $result = new ProcessResult(exitCode: 2, stderr: $stderr, command: ['tool']);

    try {
        $result->throwIfFailed();
        $this->fail('Expected a ProcessFailedException.');
    } catch (ProcessFailedException $exception) {
        $message = $exception->getMessage();

        expect(mb_check_encoding($message, 'UTF-8'))->toBeTrue()
            ->and($message)->toContain('truncated')
            ->toEndWith('END')
            ->not->toContain('START')
            ->and(substr_count($message, 'é'))->toBeLessThanOrEqual(998)
            ->and(strlen($message))->toBeLessThan(2000 + 200);
    }
});

it('says that the command timed out', function (): void {
    $result = new ProcessResult(exitCode: 143, stderr: "waiting\n", timedOut: true, command: ['sleep', '60']);

    expect(fn () => $result->throwIfFailed())->toThrow(
        ProcessFailedException::class,
        "Command \"sleep 60\" timed out.\nwaiting",
    );
});

it('shows arguments with unusual characters in quotes', function (): void {
    $result = new ProcessResult(
        exitCode: 1,
        command: ['git', 'commit', '-m', "it's a fix", '', 'a/b-c_d.e:f=g,h@i%j+k'],
    );

    expect(fn () => $result->throwIfFailed())->toThrow(
        ProcessFailedException::class,
        'Command "git commit -m \'it\'\\\'\'s a fix\' \'\' a/b-c_d.e:f=g,h@i%j+k" failed with exit code 1.',
    );
});

it(
    'ends the failure message cleanly without output',
    function (string $stdout, string $stderr): void {
        $result = new ProcessResult(exitCode: 1, stdout: $stdout, stderr: $stderr, command: ['tool']);

        try {
            $result->throwIfFailed();
            $this->fail('Expected a ProcessFailedException.');
        } catch (ProcessFailedException $exception) {
            expect($exception->getMessage())->toBe('Command "tool" failed with exit code 1.');
        }
    },
)->with([
    'both empty' => ['', ''],
    'only whitespace' => ["  \n", "\n\t "],
]);

it('explains a timeout in the context and suggestion of the failure', function (): void {
    $timedOut = new ProcessFailedException(new ProcessResult(exitCode: 143, timedOut: true, command: ['sleep', '60']));
    $failed = new ProcessFailedException(new ProcessResult(exitCode: 1, command: ['false']));

    expect($timedOut->getContext())->toContain('timeout')
        ->not->toContain('non-zero exit code')
        ->and($timedOut->getSuggestion())->toContain('timeout')
        ->and($failed->getContext())->toContain('non-zero exit code')
        ->and($failed->getSuggestion())->not->toContain('timeout');
});
