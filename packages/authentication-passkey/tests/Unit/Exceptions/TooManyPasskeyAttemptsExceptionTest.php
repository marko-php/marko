<?php

declare(strict_types=1);

use Marko\AuthenticationPasskey\Exceptions\TooManyPasskeyAttemptsException;
use Time\Duration;

it('reports the time left before another passkey attempt as a Duration', function (): void {
    $exception = TooManyPasskeyAttemptsException::lockedOut(Duration::fromSeconds(45));

    expect($exception->getRetryAfter())
        ->toBeInstanceOf(Duration::class)
        ->toEqual(Duration::fromSeconds(45));
});

it('writes Retry-After and retry_after in whole seconds, at least 1', function (
    Duration $retryAfter,
    int $seconds,
): void {
    $exception = TooManyPasskeyAttemptsException::lockedOut($retryAfter);

    expect($exception->getHeaders()['Retry-After'])->toBe((string) $seconds)
        ->and($exception->getResponseData()['retry_after'])->toBe($seconds)
        ->and($exception->getContext())->toBe(
            "Passkey assertions from this client are locked out for $seconds more seconds",
        )
        ->and($exception->getRetryAfter())->toEqual(Duration::fromSeconds($seconds));
})->with(function (): array {
    return [
        '45 seconds' => [Duration::fromSeconds(45), 45],
        '1.5 seconds rounds up' => [Duration::fromMilliseconds(1500), 2],
        'zero is at least 1' => [Duration::fromSeconds(0), 1],
    ];
});

it('reports one second of retry-after for an exception built directly', function (): void {
    $exception = new TooManyPasskeyAttemptsException(statusCode: 429, message: 'Too many passkey attempts.');

    expect($exception->getRetryAfter())->toEqual(Duration::fromSeconds(1));
});
