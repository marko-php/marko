<?php

declare(strict_types=1);

use Marko\Testing\Console\CommandResult;
use Marko\Testing\Exceptions\AssertionFailedException;

/**
 * The message and context of the failure $assertion throws.
 */
function commandAssertionFailure(
    Closure $assertion,
): string {
    try {
        $assertion();
    } catch (AssertionFailedException $exception) {
        return $exception->getMessage() . "\n" . $exception->getContext();
    }

    throw new RuntimeException('The assertion did not fail.');
}

describe('CommandResult', function (): void {
    it(
        'fails assertSuccessful, assertFailed and assertOutputContains with the output of the command',
        function (): void {
            $failed = new CommandResult('queue:work', 3, 'Partly done', 'Something is wrong');
            $succeeded = new CommandResult('queue:work', 0, 'All done', '');

            expect($succeeded->assertSuccessful())->toBe($succeeded)
                ->and($failed->assertFailed())->toBe($failed)
                ->and($succeeded->assertOutputContains('done'))->toBe($succeeded)
                ->and(commandAssertionFailure($failed->assertSuccessful(...)))
                ->toContain('queue:work')
                ->toContain('Exit code: 3')
                ->toContain('Partly done')
                ->toContain('Something is wrong')
                ->and(commandAssertionFailure($succeeded->assertFailed(...)))
                ->toContain('queue:work')
                ->toContain('Exit code: 0')
                ->toContain('All done')
                ->and(commandAssertionFailure(fn () => $failed->assertOutputContains('missing text')))
                ->toContain('missing text')
                ->toContain('Partly done')
                ->toContain('Something is wrong');
        },
    );
});
