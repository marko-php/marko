<?php

declare(strict_types=1);

namespace Marko\AuthenticationTwoFactor;

use Marko\Authentication\AuthManager;
use Marko\Authentication\Config\AuthConfig;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Authentication\Exceptions\UserPersisterException;
use Marko\Authentication\UserPersisterResolver;
use Marko\AuthenticationTwoFactor\Config\TwoFactorConfig;
use Marko\AuthenticationTwoFactor\Contracts\TotpInterface;
use Marko\AuthenticationTwoFactor\Contracts\TwoFactorAuthenticatableInterface;
use Marko\AuthenticationTwoFactor\Contracts\TwoFactorManagerInterface;
use Marko\AuthenticationTwoFactor\Event\RecoveryCodeUsedEvent;
use Marko\AuthenticationTwoFactor\Event\TwoFactorDisabledEvent;
use Marko\AuthenticationTwoFactor\Event\TwoFactorEnabledEvent;
use Marko\AuthenticationTwoFactor\Exceptions\TwoFactorException;
use Marko\Cache\Contracts\CacheInterface;
use Marko\Cache\Exceptions\CacheException;
use Marko\Cache\Exceptions\InvalidKeyException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Event\EventDispatcherInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Session\Exceptions\NoDriverException;
use Psr\Clock\ClockInterface;
use Random\RandomException;
use Time\Duration;

/**
 * Enables, confirms, verifies and disables two-factor authentication.
 *
 * Recovery codes look like "a1b2c-3d4e5" (40 random bits, single use). They are
 * stored only as SHA-256 hashes of their lowercase form: the app never shows
 * them again, so they need not be reversible like the TOTP secret.
 */
readonly class TwoFactorManager implements TwoFactorManagerInterface
{
    private const int RECOVERY_CODE_HALF_BYTES = 5;

    /**
     * How long a redeemed TOTP step stays claimed: well past the 90 seconds a step is
     * acceptable for (OtphpTotp: 30 s period, window of 1), so a claim outlives its code.
     */
    private const int TOTP_CLAIM_TTL_SECONDS = 300;

    /**
     * A claimed recovery code never expires: a spent recovery code is spent for good.
     */
    private const int RECOVERY_CLAIM_TTL_SECONDS = 0;

    public function __construct(
        private AuthManager $authManager,
        private AuthConfig $authConfig,
        private UserPersisterResolver $userPersisterResolver,
        private TotpInterface $totp,
        private TwoFactorConfig $twoFactorConfig,
        private EventDispatcherInterface $eventDispatcher,
        private ClockInterface $clock,
        private CacheInterface $cache,
    ) {}

    /**
     * @throws AuthException|ConfigNotFoundException|RandomException|TwoFactorException|UserPersisterException
     */
    public function enable(
        TwoFactorAuthenticatableInterface $user,
        string $label,
        ?string $guard = null,
    ): TwoFactorSetup {
        if ($this->isEnabled($user)) {
            throw TwoFactorException::alreadyEnabled($user->getAuthIdentifier());
        }

        $issuer = $this->twoFactorConfig->issuer();
        $secret = $this->totp->generateSecret();
        $recoveryCodes = $this->generateRecoveryCodes();

        $user->setTwoFactorSecret($secret);
        $user->setTwoFactorRecoveryCodes($this->hashRecoveryCodes($recoveryCodes));
        $user->setTwoFactorConfirmedAt(null);
        $user->setTwoFactorLastUsedStep(null);
        $this->persist($user, $guard);

        return new TwoFactorSetup(
            secret: $secret,
            provisioningUri: $this->totp->provisioningUri($secret, $label, $issuer),
            recoveryCodes: $recoveryCodes,
        );
    }

    /**
     * Activating two-factor also ends the user's other sessions and remember-me
     * devices on the guard (AuthManager::logoutOtherDevices()), since none of
     * them passed a two-factor challenge.
     *
     * @throws AuthException|CacheException|ConfigNotFoundException|InvalidDurationException|InvalidKeyException|NoDriverException|RandomException|TwoFactorException|UserPersisterException
     */
    public function confirm(
        TwoFactorAuthenticatableInterface $user,
        string $code,
        ?string $guard = null,
    ): bool {
        if ($this->isEnabled($user)) {
            throw TwoFactorException::alreadyEnabled($user->getAuthIdentifier());
        }

        $secret = $user->getTwoFactorSecret();

        if ($secret === null) {
            throw TwoFactorException::setupNotStarted($user->getAuthIdentifier());
        }

        $step = $this->totp->verify($secret, $code, $user->getTwoFactorLastUsedStep());

        if (
            $step === null
            || !$this->claimTotpStep($user, $guard, $step)
        ) {
            return false;
        }

        $user->setTwoFactorLastUsedStep($step);
        $user->setTwoFactorConfirmedAt($this->clock->now());
        $this->persist($user, $guard);
        // Sessions and remember-me cookies from before two-factor never passed it: end them,
        // keeping only the device that just confirmed
        $this->authManager->logoutOtherDevices($user, $guard);
        $this->eventDispatcher->dispatch(new TwoFactorEnabledEvent($user));

        return true;
    }

    /**
     * @throws AuthException|ConfigNotFoundException|UserPersisterException
     */
    public function disable(
        TwoFactorAuthenticatableInterface $user,
        ?string $guard = null,
    ): void {
        $wasEnabled = $this->isEnabled($user);

        $user->setTwoFactorSecret(null);
        $user->setTwoFactorRecoveryCodes([]);
        $user->setTwoFactorConfirmedAt(null);
        $user->setTwoFactorLastUsedStep(null);
        $this->persist($user, $guard);

        if ($wasEnabled) {
            $this->eventDispatcher->dispatch(new TwoFactorDisabledEvent($user));
        }
    }

    /**
     * @throws AuthException|ConfigNotFoundException|RandomException|TwoFactorException|UserPersisterException
     */
    public function regenerateRecoveryCodes(
        TwoFactorAuthenticatableInterface $user,
        ?string $guard = null,
    ): array {
        $this->ensureEnabled($user);

        $recoveryCodes = $this->generateRecoveryCodes();
        $user->setTwoFactorRecoveryCodes($this->hashRecoveryCodes($recoveryCodes));
        $this->persist($user, $guard);

        return $recoveryCodes;
    }

    public function isEnabled(
        TwoFactorAuthenticatableInterface $user,
    ): bool {
        return $user->getTwoFactorSecret() !== null
            && $user->getTwoFactorConfirmedAt() !== null;
    }

    /**
     * @throws AuthException|CacheException|ConfigNotFoundException|InvalidDurationException|InvalidKeyException|TwoFactorException|UserPersisterException
     */
    public function verify(
        TwoFactorAuthenticatableInterface $user,
        string $code,
        ?string $guard = null,
    ): bool {
        $secret = $this->ensureEnabled($user);
        $step = $this->totp->verify($secret, $code, $user->getTwoFactorLastUsedStep());

        if ($step !== null) {
            if (!$this->claimTotpStep($user, $guard, $step)) {
                return false;
            }

            $user->setTwoFactorLastUsedStep($step);
            $this->persist($user, $guard);

            return true;
        }

        return $this->useRecoveryCode($user, $code, $guard);
    }

    /**
     * Atomically claim a redeemed TOTP step for the user: only the first caller wins.
     *
     * @throws AuthException|CacheException|ConfigNotFoundException|InvalidDurationException|InvalidKeyException
     */
    private function claimTotpStep(
        TwoFactorAuthenticatableInterface $user,
        ?string $guard,
        int $step,
    ): bool {
        return $this->cache->add(
            $this->claimKey($user, $guard, 'totp', (string) $step),
            true,
            Duration::fromSeconds(self::TOTP_CLAIM_TTL_SECONDS),
        );
    }

    /**
     * Atomically claim a spent recovery code hash for the user: only the first caller wins.
     *
     * @throws AuthException|CacheException|ConfigNotFoundException|InvalidDurationException|InvalidKeyException
     */
    private function claimRecoveryCode(
        TwoFactorAuthenticatableInterface $user,
        ?string $guard,
        string $hash,
    ): bool {
        return $this->cache->add(
            $this->claimKey($user, $guard, 'recovery', $hash),
            true,
            Duration::fromSeconds(self::RECOVERY_CLAIM_TTL_SECONDS),
        );
    }

    /**
     * @throws AuthException|ConfigNotFoundException
     */
    private function claimKey(
        TwoFactorAuthenticatableInterface $user,
        ?string $guard,
        string $kind,
        string $value,
    ): string {
        return 'two_factor_redeemed.' . hash('xxh128', implode("\0", [
            $this->providerName($guard),
            (string) $user->getAuthIdentifier(),
            $kind,
            $value,
        ]));
    }

    /**
     * The name of the user provider behind the guard (the default guard when null).
     *
     * @throws AuthException|ConfigNotFoundException
     */
    private function providerName(
        ?string $guard,
    ): string {
        $guardName = $guard ?? $this->authConfig->defaultGuard();

        return $this->authConfig->guardProviderName($guardName, $this->authConfig->guardConfig($guardName));
    }

    /**
     * Spend a matching recovery code. Every stored hash is compared, so the
     * time taken does not reveal which code matched.
     *
     * @throws AuthException|CacheException|ConfigNotFoundException|InvalidDurationException|InvalidKeyException|UserPersisterException
     */
    private function useRecoveryCode(
        TwoFactorAuthenticatableInterface $user,
        string $code,
        ?string $guard,
    ): bool {
        $hash = $this->hashRecoveryCode($code);
        $remaining = [];
        $matched = false;

        foreach ($user->getTwoFactorRecoveryCodes() as $storedHash) {
            if (
                hash_equals($storedHash, $hash)
                && !$matched
            ) {
                $matched = true;

                continue;
            }

            $remaining[] = $storedHash;
        }

        if (
            !$matched
            || !$this->claimRecoveryCode($user, $guard, $hash)
        ) {
            return false;
        }

        $user->setTwoFactorRecoveryCodes($remaining);
        $this->persist($user, $guard);
        $this->eventDispatcher->dispatch(new RecoveryCodeUsedEvent($user, count($remaining)));

        return true;
    }

    /**
     * @throws TwoFactorException
     */
    private function ensureEnabled(
        TwoFactorAuthenticatableInterface $user,
    ): string {
        $secret = $user->getTwoFactorSecret();

        if (
            $secret === null
            || $user->getTwoFactorConfirmedAt() === null
        ) {
            throw TwoFactorException::notEnabled($user->getAuthIdentifier());
        }

        return $secret;
    }

    /**
     * @return list<string>
     * @throws ConfigNotFoundException|RandomException|TwoFactorException
     */
    private function generateRecoveryCodes(): array
    {
        $codes = [];

        while (count($codes) < $this->twoFactorConfig->recoveryCodeCount()) {
            $code = bin2hex(random_bytes(self::RECOVERY_CODE_HALF_BYTES))
                . '-' . bin2hex(random_bytes(self::RECOVERY_CODE_HALF_BYTES));
            $codes[$code] = $code;
        }

        return array_values($codes);
    }

    /**
     * @param list<string> $codes
     * @return list<string>
     */
    private function hashRecoveryCodes(
        array $codes,
    ): array {
        return array_map($this->hashRecoveryCode(...), $codes);
    }

    private function hashRecoveryCode(
        string $code,
    ): string {
        return hash('sha256', strtolower(trim($code)));
    }

    /**
     * Save through the persister of the guard's user provider.
     *
     * @throws AuthException|ConfigNotFoundException|UserPersisterException
     */
    private function persist(
        TwoFactorAuthenticatableInterface $user,
        ?string $guard,
    ): void {
        $guardName = $guard ?? $this->authConfig->defaultGuard();

        $this->userPersisterResolver->forGuardProvider($guardName, $this->providerName($guard))->persist($user);
    }
}
