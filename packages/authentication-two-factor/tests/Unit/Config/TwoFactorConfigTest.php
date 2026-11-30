<?php

declare(strict_types=1);

use Marko\AuthenticationTwoFactor\Config\TwoFactorConfig;
use Marko\AuthenticationTwoFactor\Exceptions\TwoFactorException;
use Marko\Testing\Fake\FakeConfigRepository;

function twoFactorConfigWith(
    string $key,
    int $value,
): TwoFactorConfig {
    return new TwoFactorConfig(new FakeConfigRepository([
        'authentication-two-factor.lockout.max_failed_attempts' => 5,
        'authentication-two-factor.lockout.lockout_seconds' => 900,
        'authentication-two-factor.lockout.max_lockout_seconds' => 86400,
        $key => $value,
    ]));
}

describe('TwoFactorConfig lockout settings', function (): void {
    it('reads the lockout settings through TwoFactorConfig and rejects values below 1', function (): void {
        $config = twoFactorConfigWith('authentication-two-factor.lockout.max_failed_attempts', 5);

        expect($config->lockoutMaxFailedAttempts())->toBe(5)
            ->and($config->lockoutSeconds())->toBe(900)
            ->and($config->maxLockoutSeconds())->toBe(86400);

        foreach ([
            'max_failed_attempts' => 'lockoutMaxFailedAttempts',
            'lockout_seconds' => 'lockoutSeconds',
            'max_lockout_seconds' => 'maxLockoutSeconds',
        ] as $key => $getter) {
            $invalid = twoFactorConfigWith("authentication-two-factor.lockout.$key", 0);

            expect(fn () => $invalid->$getter())->toThrow(TwoFactorException::class);
        }
    });
});
