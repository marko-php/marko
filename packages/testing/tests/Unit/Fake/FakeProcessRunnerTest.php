<?php

declare(strict_types=1);

use Marko\Process\Exceptions\ProcessException;
use Marko\Process\ProcessResult;
use Marko\Process\ProcessRunnerInterface;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Fake\FakeProcessRunner;
use Marko\Testing\Fake\Process\RecordedProcess;
use Time\Duration;

describe('FakeProcessRunner', function (): void {
    it('returns the result stubbed for a command that starts with the given words', function (): void {
        $runner = new FakeProcessRunner();
        $runner->stub(['git', 'status'], new ProcessResult(stdout: 'clean'))
            ->stub(['git'], new ProcessResult(stdout: 'other'))
            ->stub(['gitk'], new ProcessResult(stdout: 'gui'));

        $first = $runner->run(['git', 'status', '--short']);
        $second = $runner->run(['git', 'log']);
        $third = $runner->run(['gitk']);

        expect($runner)->toBeInstanceOf(ProcessRunnerInterface::class)
            ->and($first->stdout)->toBe('clean')
            ->and($first->command)->toBe(['git', 'status', '--short'])
            ->and($second->stdout)->toBe('other')
            ->and($third->stdout)->toBe('gui');
    });

    it('throws the exception stubbed for a command', function (): void {
        $runner = new FakeProcessRunner();
        $runner->stub(['git'], ProcessException::invalidCommand('stubbed failure'));

        expect(fn () => $runner->run(['git', 'status']))
            ->toThrow(ProcessException::class, 'stubbed failure');
    });

    it('records each command with its options', function (): void {
        $runner = new FakeProcessRunner();
        $runner->stub([], new ProcessResult());

        $runner->run(['git', 'status']);
        $runner->run(
            ['php', '-r', 'echo 1;'],
            Duration::fromSeconds(5),
            '/tmp/project',
            ['APP_ENV' => 'testing'],
            'piped input',
        );

        expect($runner->processes)->toHaveCount(2)
            ->and($runner->processes[0])->toEqual(new RecordedProcess(['git', 'status']))
            ->and($runner->processes[1]->command)->toBe(['php', '-r', 'echo 1;'])
            ->and($runner->processes[1]->timeout)->toEqual(Duration::fromSeconds(5))
            ->and($runner->processes[1]->workingDirectory)->toBe('/tmp/project')
            ->and($runner->processes[1]->env)->toBe(['APP_ENV' => 'testing'])
            ->and($runner->processes[1]->input)->toBe('piped input');
    });

    it('asserts that a command ran or did not run', function (): void {
        $runner = new FakeProcessRunner();
        $runner->stub([], new ProcessResult());
        $runner->run(['git', 'status', '--short']);

        $runner->assertRan(['git', 'status']);
        $runner->assertRan(['git']);
        $runner->assertNotRan(['git', 'log']);
        $runner->assertNotRan(['gitk']);

        expect(fn () => $runner->assertRan(['git', 'log']))
            ->toThrow(AssertionFailedException::class, "starting with 'git' 'log'")
            ->and(fn () => $runner->assertNotRan(['git', 'status']))
            ->toThrow(AssertionFailedException::class);

        try {
            $runner->assertRan(['git', 'log']);
        } catch (AssertionFailedException $exception) {
            expect($exception->getContext())->toContain("'git' 'status' '--short'");
        }
    });

    it('asserts how many commands ran, or none', function (): void {
        $runner = new FakeProcessRunner();
        $runner->stub([], new ProcessResult());

        $runner->assertNothingRan();
        $runner->assertRanCount(0);

        $runner->run(['git', 'status']);
        $runner->run(['git', 'log']);

        $runner->assertRanCount(2);

        expect(fn () => $runner->assertRanCount(1))
            ->toThrow(AssertionFailedException::class, 'Expected 1 processes but got 2.')
            ->and(fn () => $runner->assertNothingRan())
            ->toThrow(AssertionFailedException::class, 'Expected no processes');
    });

    it('rejects the same invalid arguments as the real runner', function (): void {
        $runner = new FakeProcessRunner();
        $runner->stub([], new ProcessResult());

        expect(fn () => $runner->run([]))
            ->toThrow(ProcessException::class, 'Invalid command')
            ->and(fn () => $runner->run(['git'], Duration::fromSeconds(0)))
            ->toThrow(ProcessException::class, 'Invalid timeout');

        $runner->assertNothingRan();
    });

    it('forgets stubs and commands on clear', function (): void {
        $runner = new FakeProcessRunner();
        $runner->stub([], new ProcessResult());
        $runner->run(['git', 'status']);

        $runner->clear();

        $runner->assertNothingRan();

        expect(fn () => $runner->run(['git', 'status']))
            ->toThrow(AssertionFailedException::class);
    });

    it('throws for a command without a stub', function (): void {
        $runner = new FakeProcessRunner();
        $runner->stub(['git'], new ProcessResult());

        expect(fn () => $runner->run(['rm', '-rf', 'build']))
            ->toThrow(AssertionFailedException::class, "Unexpected process: 'rm' '-rf' 'build'");

        try {
            $runner->run(['rm', '-rf', 'build']);
        } catch (AssertionFailedException $exception) {
            expect($exception->getSuggestion())->toContain("stub(['rm', '-rf', 'build'], new ProcessResult())");
        }
    });
});
