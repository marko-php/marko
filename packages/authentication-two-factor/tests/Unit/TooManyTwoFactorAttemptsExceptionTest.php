<?php

declare(strict_types=1);

use Marko\AuthenticationTwoFactor\Exceptions\TooManyTwoFactorAttemptsException;
use Time\Duration;

describe('TooManyTwoFactorAttemptsException', function (): void {
    it('writes Retry-After and retry_after in whole seconds, at least 1', function (
        Duration $retryAfter,
        int $seconds,
    ): void {
        $exception = TooManyTwoFactorAttemptsException::lockedOut(guard: 'web', retryAfter: $retryAfter);

        expect($exception->getRetryAfter())->toEqual(Duration::fromSeconds($seconds))
            ->and($exception->getHeaders()['Retry-After'])->toBe((string) $seconds)
            ->and($exception->getResponseData()['retry_after'])->toBe($seconds)
            ->and($exception->getContext())->toBe(
                "Two-factor codes for this pending user on guard 'web' are locked out for $seconds more seconds",
            );
    })->with([
        '45 seconds' => [Duration::fromSeconds(45), 45],
        '1.5 seconds rounds up' => [Duration::fromMilliseconds(1500), 2],
        'zero becomes 1' => [Duration::fromSeconds(0), 1],
    ]);
});
