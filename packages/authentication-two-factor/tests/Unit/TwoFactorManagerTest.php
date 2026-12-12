<?php

declare(strict_types=1);

use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Event\OtherDevicesLoggedOutEvent;
use Marko\Authentication\Exceptions\UserPersisterException;
use Marko\AuthenticationTwoFactor\Contracts\TwoFactorManagerInterface;
use Marko\AuthenticationTwoFactor\Event\RecoveryCodeUsedEvent;
use Marko\AuthenticationTwoFactor\Event\TwoFactorDisabledEvent;
use Marko\AuthenticationTwoFactor\Event\TwoFactorEnabledEvent;
use Marko\AuthenticationTwoFactor\Exceptions\TwoFactorException;
use Marko\AuthenticationTwoFactor\Tests\Fixtures\TwoFactorHarness;
use Marko\AuthenticationTwoFactor\Tests\Fixtures\TwoFactorUser;
use Marko\AuthenticationTwoFactor\TwoFactorLoginChallenge;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Exceptions\CacheException;
use Marko\Core\Container\Container;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeUserPersister;
use Time\Duration;

it('implements TwoFactorManagerInterface', function (): void {
    expect(new TwoFactorHarness()->manager())->toBeInstanceOf(TwoFactorManagerInterface::class);
});

describe('enable', function (): void {
    it('stores a new secret and hashed recovery codes without activating two-factor', function (): void {
        $harness = new TwoFactorHarness();

        $setup = $harness->manager()->enable($harness->user, 'ada@example.com');

        expect($harness->user->getTwoFactorSecret())->toBe($setup->secret)
            ->and($setup->secret)->toMatch('/^[A-Z2-7]{32}$/')
            ->and($harness->user->getTwoFactorConfirmedAt())->toBeNull()
            ->and($harness->manager()->isEnabled($harness->user))->toBeFalse()
            ->and($setup->recoveryCodes)->toHaveCount(8)
            ->and(array_unique($setup->recoveryCodes))->toHaveCount(8)
            ->and($harness->user->getTwoFactorRecoveryCodes())
            ->toBe(array_map(fn (string $code): string => hash('sha256', $code), $setup->recoveryCodes))
            ->and($harness->persister->persisted())->toBe([$harness->user])
            ->and($harness->events->dispatched)->toBeEmpty();
    });

    it('returns an otpauth URI with the label and configured issuer', function (): void {
        $harness = new TwoFactorHarness();

        $setup = $harness->manager()->enable($harness->user, 'ada@example.com');

        expect($setup->provisioningUri)->toStartWith('otpauth://totp/Acme%3Aada%40example.com?')
            ->and($setup->provisioningUri)->toContain('secret=' . $setup->secret);
    });

    it('issues the configured number of recovery codes', function (): void {
        $harness = new TwoFactorHarness(['authentication-two-factor.recovery_code_count' => 3]);

        expect($harness->manager()->enable($harness->user, 'ada@example.com')->recoveryCodes)->toHaveCount(3);
    });

    it('can be restarted while setup is unconfirmed', function (): void {
        $harness = new TwoFactorHarness();
        $first = $harness->manager()->enable($harness->user, 'ada@example.com');

        $second = $harness->manager()->enable($harness->user, 'ada@example.com');

        expect($second->secret)->not->toBe($first->secret)
            ->and($harness->user->getTwoFactorSecret())->toBe($second->secret);
    });

    it('refuses to replace an active secret', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();

        $harness->manager()->enable($harness->user, 'ada@example.com');
    })->throws(TwoFactorException::class, "Two-factor authentication is already enabled for user '7'");

    it('throws when the issuer is not configured', function (): void {
        $harness = new TwoFactorHarness(['authentication-two-factor.issuer' => null]);

        $harness->manager()->enable($harness->user, 'ada@example.com');
    })->throws(TwoFactorException::class, 'authentication-two-factor.issuer is not set');

    it('fails loudly when no persister can save the user', function (): void {
        $harness = new TwoFactorHarness();
        $harness->container = new Container();

        $harness->manager()->enable($harness->user, 'ada@example.com');
    })->throws(UserPersisterException::class);
});

describe('confirm', function (): void {
    it('activates two-factor with a valid first code and dispatches TwoFactorEnabledEvent', function (): void {
        $harness = new TwoFactorHarness();
        $harness->manager()->enable($harness->user, 'ada@example.com');
        $harness->persister->clear();

        $confirmed = $harness->manager()->confirm($harness->user, $harness->currentCode());

        expect($confirmed)->toBeTrue()
            ->and($harness->manager()->isEnabled($harness->user))->toBeTrue()
            ->and($harness->user->getTwoFactorConfirmedAt()?->getTimestamp())->toBe(1700000000)
            ->and($harness->user->getTwoFactorLastUsedStep())->toBe(intdiv(1700000000, 30))
            ->and($harness->persister->persisted())->toBe([$harness->user])
            ->and($harness->events->dispatched(TwoFactorEnabledEvent::class))->toHaveCount(1);
    });

    it('ends the user\'s other remember-me devices when two-factor becomes active', function (): void {
        $harness = new TwoFactorHarness();
        $harness->manager()->enable($harness->user, 'ada@example.com');
        $harness->user->setRememberToken('hash-from-another-device');
        $harness->user->setRememberTokenExpiresAt(new DateTimeImmutable('+30 days'));

        $harness->manager()->confirm($harness->user, $harness->currentCode());

        $loggedOut = $harness->events->dispatched(OtherDevicesLoggedOutEvent::class);
        expect($harness->user->getRememberToken())->toBeNull()
            ->and($loggedOut)->toHaveCount(1)
            ->and($loggedOut[0]->user)->toBe($harness->user);
    });

    it('rejects a wrong code and leaves two-factor inactive', function (): void {
        $harness = new TwoFactorHarness();
        $harness->manager()->enable($harness->user, 'ada@example.com');
        $harness->persister->clear();

        expect($harness->manager()->confirm($harness->user, '000000'))->toBeFalse()
            ->and($harness->manager()->isEnabled($harness->user))->toBeFalse()
            ->and($harness->persister->persisted())->toBeEmpty()
            ->and($harness->events->dispatched)->toBeEmpty();
    });

    it('throws when enable() was never called', function (): void {
        $harness = new TwoFactorHarness();

        $harness->manager()->confirm($harness->user, '123456');
    })->throws(TwoFactorException::class, "User '7' has no two-factor secret to confirm");

    it('throws when two-factor is already confirmed', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();

        $harness->manager()->confirm($harness->user, $harness->currentCode());
    })->throws(TwoFactorException::class, 'already enabled');
});

describe('verify', function (): void {
    it('accepts a current TOTP code and stores its step', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();

        expect($harness->manager()->verify($harness->user, $harness->currentCode()))->toBeTrue()
            ->and($harness->user->getTwoFactorLastUsedStep())->toBe(intdiv(1700000030, 30))
            ->and($harness->persister->persisted())->toBe([$harness->user]);
    });

    it('rejects a replayed TOTP code', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();
        $code = $harness->currentCode();
        $harness->manager()->verify($harness->user, $code);

        expect($harness->manager()->verify($harness->user, $code))->toBeFalse();
    });

    it('accepts a recovery code once and stores only the remaining hashes', function (): void {
        $harness = new TwoFactorHarness();
        $codes = $harness->enableTwoFactor();

        expect($harness->manager()->verify($harness->user, $codes[2]))->toBeTrue()
            ->and($harness->user->getTwoFactorRecoveryCodes())->toHaveCount(7)
            ->and($harness->user->getTwoFactorRecoveryCodes())->not->toContain(hash('sha256', $codes[2]))
            ->and($harness->user->getTwoFactorRecoveryCodes())->not->toContain($codes[0])
            ->and($harness->persister->persisted())->toBe([$harness->user])
            ->and($harness->manager()->verify($harness->user, $codes[2]))->toBeFalse();
    });

    it('accepts a recovery code typed in upper case or with surrounding spaces', function (): void {
        $harness = new TwoFactorHarness();
        $codes = $harness->enableTwoFactor();

        expect($harness->manager()->verify($harness->user, '  ' . strtoupper($codes[0]) . ' '))->toBeTrue();
    });

    it('dispatches RecoveryCodeUsedEvent with the remaining count', function (): void {
        $harness = new TwoFactorHarness();
        $codes = $harness->enableTwoFactor();

        $harness->manager()->verify($harness->user, $codes[0]);

        $events = $harness->events->dispatched(RecoveryCodeUsedEvent::class);
        expect($events)->toHaveCount(1)
            ->and($events[0]->remainingCodes)->toBe(7)
            ->and($events[0]->user)->toBe($harness->user);
    });

    it('rejects an unknown code without persisting', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();

        expect($harness->manager()->verify($harness->user, 'abcde-12345'))->toBeFalse()
            ->and($harness->persister->persisted())->toBeEmpty();
    });

    it('throws for a user without two-factor enabled', function (): void {
        $harness = new TwoFactorHarness();

        $harness->manager()->verify($harness->user, '123456');
    })->throws(TwoFactorException::class, "Two-factor authentication is not enabled for user '7'");
});

describe('regenerateRecoveryCodes', function (): void {
    it('replaces every recovery code', function (): void {
        $harness = new TwoFactorHarness();
        $old = $harness->enableTwoFactor();

        $new = $harness->manager()->regenerateRecoveryCodes($harness->user);

        expect($new)->toHaveCount(8)
            ->and(array_intersect($new, $old))->toBeEmpty()
            ->and($harness->user->getTwoFactorRecoveryCodes())
            ->toBe(array_map(fn (string $code): string => hash('sha256', $code), $new))
            ->and($harness->persister->persisted())->toBe([$harness->user])
            ->and($harness->manager()->verify($harness->user, $old[0]))->toBeFalse();
    });

    it('throws for a user without two-factor enabled', function (): void {
        $harness = new TwoFactorHarness();

        $harness->manager()->regenerateRecoveryCodes($harness->user);
    })->throws(TwoFactorException::class, 'not enabled');
});

describe('disable', function (): void {
    it('clears the two-factor state and dispatches TwoFactorDisabledEvent', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();

        $harness->manager()->disable($harness->user);

        expect($harness->user->getTwoFactorSecret())->toBeNull()
            ->and($harness->user->getTwoFactorRecoveryCodes())->toBe([])
            ->and($harness->user->getTwoFactorConfirmedAt())->toBeNull()
            ->and($harness->user->getTwoFactorLastUsedStep())->toBeNull()
            ->and($harness->manager()->isEnabled($harness->user))->toBeFalse()
            ->and($harness->persister->persisted())->toBe([$harness->user])
            ->and($harness->events->dispatched(TwoFactorDisabledEvent::class))->toHaveCount(1);
    });

    it('does not dispatch TwoFactorDisabledEvent when two-factor was never confirmed', function (): void {
        $harness = new TwoFactorHarness();
        $harness->manager()->enable($harness->user, 'ada@example.com');

        $harness->manager()->disable($harness->user);

        expect($harness->user->getTwoFactorSecret())->toBeNull()
            ->and($harness->events->dispatched(TwoFactorDisabledEvent::class))->toBeEmpty();
    });
});

describe('concurrent TOTP redemption', function (): void {
    it(
        'rejects a TOTP code already redeemed through another copy of the same user loaded before the first was saved',
        function (): void {
            $harness = new TwoFactorHarness();
            $harness->enableTwoFactor();
            $stale = clone $harness->user;
            $code = $harness->currentCode();
            $harness->manager()->verify($harness->user, $code);
            $harness->persister->clear();

            $accepted = $harness->manager()->verify($stale, $code);

            expect($accepted)->toBeFalse()
                ->and($harness->persister->persisted())->toBeEmpty()
                ->and($stale->getTwoFactorLastUsedStep())->toBe(intdiv(1700000000, 30));
        },
    );

    it(
        'activates two-factor only once when the same first code is confirmed through two copies of the user',
        function (): void {
            $harness = new TwoFactorHarness();
            $harness->manager()->enable($harness->user, 'ada@example.com');
            $stale = clone $harness->user;
            $code = $harness->currentCode();
            $harness->persister->clear();

            $first = $harness->manager()->confirm($harness->user, $code);
            $second = $harness->manager()->confirm($stale, $code);

            expect($first)->toBeTrue()
                ->and($second)->toBeFalse()
                ->and($harness->persister->persisted())->toBe([$harness->user])
                ->and($harness->events->dispatched(TwoFactorEnabledEvent::class))->toHaveCount(1)
                ->and($stale->getTwoFactorConfirmedAt())->toBeNull();
        },
    );

    it('accepts the same TOTP code for the same user id under a different user provider', function (): void {
        $harness = new TwoFactorHarness();
        configureAdminGuard($harness, provider: 'admins');
        $harness->container->instance(AdminUserPersister::class, new AdminUserPersister());
        $harness->enableTwoFactor();
        $adminCopy = clone $harness->user;
        $code = $harness->currentCode();

        $webAccepted = $harness->manager()->verify($harness->user, $code, 'web');
        $adminAccepted = $harness->manager()->verify($adminCopy, $code, 'admin');

        expect($webAccepted)->toBeTrue()
            ->and($adminAccepted)->toBeTrue();
    });

    it('accepts the same TOTP code for a different user with the same secret and step', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();
        $other = new TwoFactorUser(id: 8);
        $other->setTwoFactorSecret($harness->user->getTwoFactorSecret());
        $other->setTwoFactorConfirmedAt($harness->user->getTwoFactorConfirmedAt());
        $other->setTwoFactorLastUsedStep($harness->user->getTwoFactorLastUsedStep());
        $code = $harness->currentCode();

        $first = $harness->manager()->verify($harness->user, $code);
        $second = $harness->manager()->verify($other, $code);

        expect($first)->toBeTrue()
            ->and($second)->toBeTrue();
    });

    it('rejects a TOTP code redeemed through another guard that shares the same user provider', function (): void {
        $harness = new TwoFactorHarness();
        configureAdminGuard($harness);
        $harness->enableTwoFactor();
        $adminCopy = clone $harness->user;
        $code = $harness->currentCode();
        $harness->manager()->verify($harness->user, $code, 'web');

        expect($harness->manager()->verify($adminCopy, $code, 'admin'))->toBeFalse();
    });

    it('accepts the next TOTP step after a step was redeemed', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();
        $stale = clone $harness->user;
        $harness->manager()->verify($harness->user, $harness->currentCode());
        $harness->clock->travel('+30 seconds');

        expect($harness->manager()->verify($stale, $harness->currentCode()))->toBeTrue();
    });

    it(
        'still rejects a redeemed TOTP step through a stale copy while the code is inside the acceptance window',
        function (): void {
            $harness = new TwoFactorHarness();
            $harness->enableTwoFactor();
            $stale = clone $harness->user;
            $code = $harness->currentCode();
            $harness->manager()->verify($harness->user, $code);
            $harness->clock->travel('+30 seconds');

            expect($harness->manager()->verify($stale, $code))->toBeFalse();
        },
    );
});

describe('concurrent recovery code redemption', function (): void {
    it(
        'rejects a recovery code already spent through another copy of the same user, without persisting or dispatching RecoveryCodeUsedEvent again',
        function (): void {
            $harness = new TwoFactorHarness();
            $codes = $harness->enableTwoFactor();
            $stale = clone $harness->user;

            $first = $harness->manager()->verify($harness->user, $codes[0]);
            $second = $harness->manager()->verify($stale, $codes[0]);

            expect($first)->toBeTrue()
                ->and($second)->toBeFalse()
                ->and($harness->persister->persisted())->toBe([$harness->user])
                ->and($harness->events->dispatched(RecoveryCodeUsedEvent::class))->toHaveCount(1)
                ->and($stale->getTwoFactorRecoveryCodes())->toHaveCount(8);
        },
    );

    it(
        'still rejects a spent recovery code through a stale copy after the cache default TTL has passed',
        function (): void {
            $harness = new TwoFactorHarness();
            $codes = $harness->enableTwoFactor();
            $stale = clone $harness->user;
            $harness->manager()->verify($harness->user, $codes[0]);
            $harness->clock->travel('+2 hours');

            expect($harness->manager()->verify($stale, $codes[0]))->toBeFalse();
        },
    );

    it('lets a cache failure propagate instead of accepting the code', function (string $kind): void {
        $harness = new TwoFactorHarness();
        $codes = $harness->enableTwoFactor();
        $code = $kind === 'totp' ? $harness->currentCode() : $codes[0];
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('add')->willThrowException(new CacheException('add failed'));
        $harness->useCache($cache);

        expect(fn (): bool => $harness->manager()->verify($harness->user, $code))->toThrow(CacheException::class)
            ->and($harness->persister->persisted())->toBeEmpty()
            ->and($harness->events->dispatched)->toBeEmpty();
    })->with(['totp', 'recovery']);
});

describe('persistence per guard', function (): void {
    it('saves through the persister of the guard user provider', function (): void {
        $harness = new TwoFactorHarness();
        $harness->authConfig = new AuthConfig(new FakeConfigRepository([
            'authentication.default.guard' => 'web',
            'authentication.default.provider' => 'users',
            'authentication.guards' => [
                'web' => ['driver' => 'session'],
                'admin' => ['driver' => 'session', 'provider' => 'admins'],
            ],
            'authentication.providers' => [
                'users' => [],
                'admins' => ['persister' => AdminUserPersister::class],
            ],
        ]));
        $harness->container->instance(AdminUserPersister::class, new AdminUserPersister());

        $harness->manager()->enable($harness->user, 'ada@example.com', 'admin');

        expect($harness->persister->persisted())->toBeEmpty()
            ->and($harness->container->get(AdminUserPersister::class)->persisted())->toBe([$harness->user]);
    });
});

/**
 * Adds an 'admin' guard to the harness's default auth config, on the given user provider.
 */
function configureAdminGuard(
    TwoFactorHarness $harness,
    ?string $provider = null,
): void {
    $adminGuard = ['driver' => 'session'];

    if ($provider !== null) {
        $adminGuard['provider'] = $provider;
    }

    $harness->authConfig = new AuthConfig(new FakeConfigRepository([
        'authentication.default.guard' => 'web',
        'authentication.default.provider' => 'users',
        'authentication.remember.cookie.prefix' => 'remember_',
        'authentication.guards' => [
            'web' => ['driver' => 'session', 'challenges' => [TwoFactorLoginChallenge::class]],
            'admin' => $adminGuard,
        ],
        'authentication.providers' => [
            'users' => [],
            'admins' => ['persister' => AdminUserPersister::class],
        ],
    ]));
}

class AdminUserPersister extends FakeUserPersister {}

describe('claim lifetimes', function (): void {
    it('claims a redeemed TOTP step for 300 seconds', function (): void {
        $harness = new TwoFactorHarness();
        $harness->enableTwoFactor();
        $cache = $harness->recordCache();

        $harness->manager()->verify($harness->user, $harness->currentCode());

        expect($cache->ttls('add', ''))->toEqual([Duration::fromSeconds(300)]);
    });

    it('claims a spent recovery code with a zero Duration so the claim never expires', function (): void {
        $harness = new TwoFactorHarness();
        $codes = $harness->enableTwoFactor();
        $cache = $harness->recordCache();

        $harness->manager()->verify($harness->user, $codes[0]);

        expect($cache->ttls('add', ''))->toEqual([Duration::fromSeconds(0)]);
    });

    it('still blocks reuse of a claim stored before the upgrade as true', function (string $kind): void {
        $harness = new TwoFactorHarness();
        $codes = $harness->enableTwoFactor();
        $cache = $harness->recordCache();
        $stale = clone $harness->user;
        $code = $kind === 'totp' ? $harness->currentCode() : $codes[0];
        $harness->manager()->verify($harness->user, $code);
        $claimKeys = array_column($cache->writes, 'key');
        $cache->clear();
        foreach ($claimKeys as $key) {
            $cache->set($key, true);
        }

        expect($harness->manager()->verify($stale, $code))->toBeFalse();
    })->with(['totp', 'recovery']);
});
