<?php

declare(strict_types=1);

use Marko\AuthenticationTwoFactor\Config\TwoFactorConfig;
use Marko\AuthenticationTwoFactor\Exceptions\TwoFactorException;
use Marko\Testing\Fake\FakeConfigRepository;
use Time\Duration;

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

        expect($config->lockoutMaxFailedAttempts())->toBe(5);

        foreach ([
            'max_failed_attempts' => 'lockoutMaxFailedAttempts',
            'lockout_seconds' => 'lockout',
            'max_lockout_seconds' => 'maxLockout',
        ] as $key => $getter) {
            $invalid = twoFactorConfigWith("authentication-two-factor.lockout.$key", 0);

            expect(fn () => $invalid->$getter())->toThrow(TwoFactorException::class);
        }
    });
});

describe('TwoFactorConfig durations', function (): void {
    it('returns the throttle decay, lockout and max lockout from config as Durations', function (): void {
        $config = new TwoFactorConfig(new FakeConfigRepository([
            'authentication-two-factor.throttle.decay_seconds' => 45,
            'authentication-two-factor.lockout.lockout_seconds' => 900,
            'authentication-two-factor.lockout.max_lockout_seconds' => 86400,
        ]));

        expect($config->throttleDecay())->toEqual(Duration::fromSeconds(45))
            ->and($config->lockout())->toEqual(Duration::fromSeconds(900))
            ->and($config->maxLockout())->toEqual(Duration::fromSeconds(86400));
    });

    it('rejects a throttle decay below 1', function (): void {
        $config = twoFactorConfigWith('authentication-two-factor.throttle.decay_seconds', 0);

        expect(fn () => $config->throttleDecay())->toThrow(TwoFactorException::class);
    });

    it('reads the shipped defaults as whole seconds', function (): void {
        $defaults = require dirname(__DIR__, 3) . '/config/authentication-two-factor.php';
        $config = new TwoFactorConfig(new FakeConfigRepository([
            'authentication-two-factor.throttle.decay_seconds' => $defaults['throttle']['decay_seconds'],
            'authentication-two-factor.lockout.lockout_seconds' => $defaults['lockout']['lockout_seconds'],
            'authentication-two-factor.lockout.max_lockout_seconds' => $defaults['lockout']['max_lockout_seconds'],
        ]));

        expect($config->throttleDecay())->toEqual(Duration::fromSeconds(60))
            ->and($config->lockout())->toEqual(Duration::fromSeconds(900))
            ->and($config->maxLockout())->toEqual(Duration::fromSeconds(86400));
    });
});
