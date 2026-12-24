<?php

declare(strict_types=1);

namespace Marko\Authentication\Config;

use Marko\Authentication\Exceptions\AuthException;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Time\Duration;

readonly class AuthConfig
{
    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    public function defaultGuard(): string
    {
        return $this->config->getString('authentication.default.guard');
    }

    public function defaultProvider(): string
    {
        return $this->config->getString('authentication.default.provider');
    }

    /**
     * The default provider name, or null when authentication.default.provider is not set.
     */
    public function defaultProviderOrNull(): ?string
    {
        return $this->config->has('authentication.default.provider')
            ? $this->config->getString('authentication.default.provider')
            : null;
    }

    /**
     * The provider a guard authenticates against: its `provider` key, falling back to
     * authentication.default.provider. Null means neither is set, so the app's
     * bindings (UserProviderInterface, UserPersisterInterface) serve the guard.
     *
     * @param array<string, mixed> $guardConfig
     * @throws AuthException
     */
    public function guardProviderName(
        string $guard,
        array $guardConfig,
    ): ?string {
        $providerName = array_key_exists('provider', $guardConfig)
            ? $guardConfig['provider']
            : $this->defaultProviderOrNull();

        if ($providerName === null) {
            return null;
        }

        if (
            !is_string($providerName)
            || $providerName === ''
        ) {
            throw AuthException::invalidGuardProvider($guard);
        }

        return $providerName;
    }

    /**
     * The guards as configured. An entry is not checked here, so it may be something else than an array.
     *
     * @return array<string, mixed>
     */
    public function guards(): array
    {
        return $this->config->getArray('authentication.guards');
    }

    /**
     * One guard's entry in authentication.guards. Features that act on a guard's
     * users by guard name (e.g. two-factor) pass it to guardProviderName().
     *
     * @return array<string, mixed>
     * @throws AuthException|ConfigNotFoundException
     */
    public function guardConfig(
        string $guard,
    ): array {
        $guards = $this->guards();

        if (!array_key_exists($guard, $guards)) {
            throw AuthException::undefinedGuard(
                guard: $guard,
                configuredGuards: array_map(strval(...), array_keys($guards)),
            );
        }

        return is_array($guards[$guard]) ? $guards[$guard] : [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function providers(): array
    {
        return $this->config->getArray('authentication.providers');
    }

    /**
     * The configured providers, or null when authentication.providers is not set.
     *
     * @return array<string, mixed>|null
     */
    public function providersOrNull(): ?array
    {
        return $this->config->has('authentication.providers')
            ? $this->config->getArray('authentication.providers')
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function passwordConfig(): array
    {
        return $this->config->getArray('authentication.password');
    }

    /**
     * @return array<string, mixed>
     */
    public function rememberConfig(): array
    {
        return $this->config->getArray('authentication.remember');
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function bcryptCost(): int
    {
        return $this->config->getInt('authentication.password.bcrypt.cost');
    }

    /**
     * The fewest characters AuthRules::password() accepts by default.
     *
     * @throws AuthException|ConfigNotFoundException
     */
    public function passwordMinLength(): int
    {
        return $this->positiveInt('authentication.password.min');
    }

    /**
     * Whether AuthRules::password() requires an uppercase and a lowercase letter by default.
     *
     * @throws ConfigNotFoundException
     */
    public function passwordRequiresMixedCase(): bool
    {
        return $this->config->getBool('authentication.password.mixed_case');
    }

    /**
     * Whether AuthRules::password() requires a letter by default.
     *
     * @throws ConfigNotFoundException
     */
    public function passwordRequiresLetters(): bool
    {
        return $this->config->getBool('authentication.password.letters');
    }

    /**
     * Whether AuthRules::password() requires a number by default.
     *
     * @throws ConfigNotFoundException
     */
    public function passwordRequiresNumbers(): bool
    {
        return $this->config->getBool('authentication.password.numbers');
    }

    /**
     * Whether AuthRules::password() requires a symbol by default.
     *
     * @throws ConfigNotFoundException
     */
    public function passwordRequiresSymbols(): bool
    {
        return $this->config->getBool('authentication.password.symbols');
    }

    /**
     * How long a remember-me login lasts.
     *
     * @throws ConfigNotFoundException|InvalidDurationException
     */
    public function rememberLifetime(): Duration
    {
        return Durations::ofMinutes(
            $this->config->getInt('authentication.remember.lifetime'),
            'authentication.remember.lifetime',
        );
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function rememberCookiePrefix(): string
    {
        return $this->config->getString('authentication.remember.cookie.prefix');
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function rememberCookiePath(): string
    {
        return $this->config->getString('authentication.remember.cookie.path');
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function rememberCookieDomain(): ?string
    {
        $domain = $this->config->getString('authentication.remember.cookie.domain');

        return $domain !== '' ? $domain : null;
    }

    /**
     * Whether the remember cookie is marked Secure. A null config value follows
     * the session cookie's secure flag so both cookies stay consistent.
     *
     * @throws ConfigNotFoundException
     */
    public function rememberCookieSecure(): bool
    {
        $secure = $this->config->get('authentication.remember.cookie.secure');

        if ($secure === null) {
            return $this->config->getBool('session.cookie.secure');
        }

        return (bool) $secure;
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function rememberCookieHttpOnly(): bool
    {
        return $this->config->getBool('authentication.remember.cookie.http_only');
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function rememberCookieSameSite(): string
    {
        return $this->config->getString('authentication.remember.cookie.same_site');
    }

    /**
     * @throws ConfigNotFoundException
     */
    public function throttleEnabled(): bool
    {
        return $this->config->getBool('authentication.throttle.enabled');
    }

    /**
     * Failed logins allowed within the decay window before a lockout.
     *
     * @throws ConfigNotFoundException
     */
    public function throttleMaxAttempts(): int
    {
        return $this->config->getInt('authentication.throttle.max_attempts');
    }

    /**
     * How long failed logins are counted for.
     *
     * @throws ConfigNotFoundException|InvalidDurationException
     */
    public function throttleDecay(): Duration
    {
        return Durations::ofSeconds(
            $this->config->getInt('authentication.throttle.decay_seconds'),
            'authentication.throttle.decay_seconds',
        );
    }

    /**
     * Length of the first lockout; each further lockout doubles it.
     *
     * @throws ConfigNotFoundException|InvalidDurationException
     */
    public function throttleLockout(): Duration
    {
        return Durations::ofSeconds(
            $this->config->getInt('authentication.throttle.lockout_seconds'),
            'authentication.throttle.lockout_seconds',
        );
    }

    /**
     * The longest a lockout can grow to.
     *
     * @throws ConfigNotFoundException|InvalidDurationException
     */
    public function throttleMaxLockout(): Duration
    {
        return Durations::ofSeconds(
            $this->config->getInt('authentication.throttle.max_lockout_seconds'),
            'authentication.throttle.max_lockout_seconds',
        );
    }

    /**
     * The user provider password reset looks users up in.
     *
     * @throws ConfigNotFoundException
     */
    public function passwordResetProvider(): string
    {
        return $this->config->getString('authentication.password_reset.provider');
    }

    /**
     * How long a password reset token stays valid.
     *
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    public function passwordResetExpire(): Duration
    {
        return Durations::ofSeconds(
            $this->positiveInt('authentication.password_reset.expire_seconds'),
            'authentication.password_reset.expire_seconds',
        );
    }

    /**
     * The minimum time between two reset link requests for one user.
     *
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    public function passwordResetThrottle(): Duration
    {
        return Durations::ofSeconds(
            $this->positiveInt('authentication.password_reset.throttle_seconds'),
            'authentication.password_reset.throttle_seconds',
        );
    }

    /**
     * How long a password confirmation stays valid.
     *
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    public function passwordConfirmationTimeout(): Duration
    {
        return Durations::ofSeconds(
            $this->positiveInt('authentication.password_confirmation.timeout_seconds'),
            'authentication.password_confirmation.timeout_seconds',
        );
    }

    /**
     * The URL path AuthMiddleware redirects a guest to.
     *
     * @throws ConfigNotFoundException
     */
    public function loginRedirect(): string
    {
        return $this->config->getString('authentication.redirects.login');
    }

    /**
     * The URL path GuestMiddleware redirects a signed-in user to.
     *
     * @throws ConfigNotFoundException
     */
    public function homeRedirect(): string
    {
        return $this->config->getString('authentication.redirects.home');
    }

    /**
     * The URL path RequirePasswordConfirmationMiddleware redirects browsers to.
     *
     * @throws ConfigNotFoundException
     */
    public function passwordConfirmationRoute(): string
    {
        return $this->config->getString('authentication.password_confirmation.route');
    }

    /**
     * Password confirmation attempts one user may make within the decay window.
     *
     * @throws AuthException|ConfigNotFoundException
     */
    public function passwordConfirmationThrottleMaxAttempts(): int
    {
        return $this->positiveInt('authentication.password_confirmation.throttle.max_attempts');
    }

    /**
     * How long password confirmation attempts are counted for.
     *
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    public function passwordConfirmationThrottleDecay(): Duration
    {
        return Durations::ofSeconds(
            $this->positiveInt('authentication.password_confirmation.throttle.decay_seconds'),
            'authentication.password_confirmation.throttle.decay_seconds',
        );
    }

    /**
     * The name of the route EmailVerifierInterface signs verification links for.
     *
     * @throws ConfigNotFoundException
     */
    public function verificationVerifyRoute(): string
    {
        return $this->config->getString('authentication.verification.verify_route');
    }

    /**
     * The URL path EnsureEmailVerifiedMiddleware redirects unverified browsers to.
     *
     * @throws ConfigNotFoundException
     */
    public function verificationNoticeRoute(): string
    {
        return $this->config->getString('authentication.verification.notice_route');
    }

    /**
     * How long a verification link stays valid.
     *
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    public function verificationExpire(): Duration
    {
        return Durations::ofSeconds(
            $this->positiveInt('authentication.verification.expire_seconds'),
            'authentication.verification.expire_seconds',
        );
    }

    /**
     * The minimum time between two verification links for one user.
     *
     * @throws AuthException|ConfigNotFoundException|InvalidDurationException
     */
    public function verificationThrottle(): Duration
    {
        return Durations::ofSeconds(
            $this->positiveInt('authentication.verification.throttle_seconds'),
            'authentication.verification.throttle_seconds',
        );
    }

    /**
     * @throws AuthException|ConfigNotFoundException
     */
    private function positiveInt(
        string $key,
    ): int {
        $value = $this->config->getInt($key);

        if ($value < 1) {
            throw AuthException::invalidPositiveSetting(key: $key, value: $value);
        }

        return $value;
    }
}
