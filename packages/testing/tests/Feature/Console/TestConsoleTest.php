<?php

declare(strict_types=1);

use Marko\Core\Exceptions\CommandException;
use Marko\Testing\Console\CommandResult;
use Marko\Testing\Console\TestConsole;

function consoleAppPath(): string
{
    return dirname(__DIR__, 2) . '/fixtures/console-app';
}

describe('TestConsole', function (): void {
    it('runs a command and captures its exit code and output', function (): void {
        $result = TestConsole::boot(consoleAppPath())->run('fixture:hello');

        expect($result)->toBeInstanceOf(CommandResult::class)
            ->and($result->command)->toBe('fixture:hello')
            ->and($result->exitCode)->toBe(0)
            ->and($result->stdout)->toBe("Hello from the fixture\n");
    });

    it('captures the error output of a command', function (): void {
        $result = TestConsole::boot(consoleAppPath())->run('fixture:warn');

        expect($result->exitCode)->toBe(3)
            ->and($result->stdout)->toBe("Partly done\n")
            ->and($result->stderr)->toBe("Something is wrong\n");
    });

    it('passes arguments and options to the command', function (): void {
        $result = TestConsole::boot(consoleAppPath())->run('fixture:echo', ['--once', '--queue=emails', 'ada']);

        expect($result->stdout)->toContain('once=yes queue=emails name=ada');
    });

    it('never asks the terminal', function (): void {
        $result = TestConsole::boot(consoleAppPath())->run('fixture:echo');

        expect($result->stdout)->toContain('interactive=no');
    });

    it('lets the exception of a command through', function (): void {
        $console = TestConsole::boot(consoleAppPath());

        expect(fn () => $console->run('fixture:explode'))
            ->toThrow(LogicException::class, 'The fixture command exploded')
            ->and(fn () => $console->run('fixture:missing'))
            ->toThrow(CommandException::class);
    });
});
