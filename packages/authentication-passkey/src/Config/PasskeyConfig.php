<?php

declare(strict_types=1);

namespace Marko\AuthenticationPasskey\Config;

use Marko\AuthenticationPasskey\Exceptions\PasskeyConfigurationException;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Time\Duration;
use Uri\Rfc3986\Uri;
use Uri\Rfc3986\UriType;

/**
 * Typed, validated access to config/authentication-passkey.php. Every value
 * is required and checked when read; nothing falls back to a default here.
 */
readonly class PasskeyConfig
{
    private const string DOMAIN_PATTERN = '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/';

    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    /**
     * The relying party id: a lower-case domain without scheme or port.
     *
     * @throws PasskeyConfigurationException
     */
    public function relyingPartyId(): string
    {
        $id = $this->config->get('authentication-passkey.relying_party.id');

        if (
            !is_string($id)
            || trim($id) === ''
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: 'relying_party.id',
                problem: 'must be set to your site\'s domain',
                value: $id,
                suggestion: 'Set PASSKEY_RP_ID (or authentication-passkey.relying_party.id) to the domain users sign in on, e.g. example.com',
            );
        }

        $id = strtolower(trim($id));

        if (
            preg_match(self::DOMAIN_PATTERN, $id) !== 1
            || filter_var($id, FILTER_VALIDATE_IP) !== false
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: 'relying_party.id',
                problem: 'must be a domain name without scheme, port or path',
                value: $id,
                suggestion: 'Use the bare domain, e.g. example.com rather than https://example.com:443/. IP addresses cannot be relying party ids; use localhost while developing',
            );
        }

        return $id;
    }

    /**
     * The name browsers show while the user creates a passkey.
     *
     * @throws PasskeyConfigurationException
     */
    public function relyingPartyName(): string
    {
        $name = $this->config->get('authentication-passkey.relying_party.name');

        if (
            !is_string($name)
            || trim($name) === ''
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: 'relying_party.name',
                problem: 'must be set to your site\'s name',
                value: $name,
                suggestion: 'Set PASSKEY_RP_NAME (or authentication-passkey.relying_party.name) to the name users know your site by, e.g. "Acme"',
            );
        }

        return trim($name);
    }

    /**
     * The exact origins passkey responses may come from, normalised to
     * scheme://host[:port] in lower case.
     *
     * @return list<string>
     * @throws PasskeyConfigurationException
     */
    public function allowedOrigins(): array
    {
        $origins = $this->config->get('authentication-passkey.allowed_origins');

        if (
            !is_array($origins)
            || $origins === []
            || !array_is_list($origins)
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: 'allowed_origins',
                problem: 'must be a non-empty list of origins',
                value: $origins,
                suggestion: 'Set PASSKEY_ALLOWED_ORIGINS (comma-separated) or authentication-passkey.allowed_origins to the origins your passkey pages are served from, e.g. https://example.com',
            );
        }

        $relyingPartyId = $this->relyingPartyId();

        return array_map(
            $this->normaliseOrigin(?, $relyingPartyId),
            $origins,
        );
    }

    /**
     * The session guard passkeys sign users in with.
     *
     * @throws PasskeyConfigurationException
     */
    public function guard(): string
    {
        $guard = $this->config->get('authentication-passkey.guard');

        if (
            !is_string($guard)
            || $guard === ''
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: 'guard',
                problem: 'must name a guard from authentication.guards',
                value: $guard,
                suggestion: 'Set authentication-passkey.guard to a session guard, e.g. "session"',
            );
        }

        return $guard;
    }

    /**
     * @throws PasskeyConfigurationException|InvalidDurationException
     */
    public function timeout(): Duration
    {
        return Durations::ofSeconds(
            $this->positiveInt('authentication-passkey.timeout_seconds', 'e.g. 300 for five minutes'),
            'authentication-passkey.timeout_seconds',
        );
    }

    /**
     * @throws PasskeyConfigurationException
     */
    public function throttleMaxAttempts(): int
    {
        return $this->positiveInt('authentication-passkey.throttle.max_attempts', 'e.g. 5');
    }

    /**
     * @throws PasskeyConfigurationException|InvalidDurationException
     */
    public function throttleDecay(): Duration
    {
        return Durations::ofSeconds(
            $this->positiveInt('authentication-passkey.throttle.decay_seconds', 'e.g. 60'),
            'authentication-passkey.throttle.decay_seconds',
        );
    }

    /**
     * @throws PasskeyConfigurationException
     */
    private function positiveInt(
        string $key,
        string $example,
    ): int {
        $value = $this->config->get($key);

        if (
            !is_int($value)
            || $value < 1
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: substr($key, strlen('authentication-passkey.')),
                problem: 'must be a positive integer',
                value: $value,
                suggestion: "Set $key to a whole number of 1 or more, $example",
            );
        }

        return $value;
    }

    /**
     * @throws PasskeyConfigurationException
     */
    private function normaliseOrigin(
        mixed $origin,
        string $relyingPartyId,
    ): string {
        $normalised = is_string($origin) ? strtolower(trim($origin)) : '';
        $uri = is_string($origin) ? Uri::parse($normalised) : null;

        if (
            $uri === null
            || $uri->getUriType() !== UriType::Uri
            || in_array($uri->getRawHost(), [null, ''], true)
            || $uri->getRawUserInfo() !== null
            || $uri->getRawQuery() !== null
            || $uri->getRawFragment() !== null
            || $uri->getRawPath() !== ''
            || ($uri->getPort() ?? 0) > 65535
            // Padded ports (":000443") are read as 443 by RFC 3986; browsers never send them.
            || preg_match('/:\d{6,}$/', $normalised) === 1
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: 'allowed_origins',
                problem: 'must contain origins of the form scheme://host[:port]',
                value: $origin,
                suggestion: 'List each origin without a path, query or trailing slash, e.g. https://example.com or https://app.example.com:8443',
            );
        }

        $scheme = $uri->getRawScheme();
        $host = $uri->getRawHost();
        $isLocalhost = $host === 'localhost'
            || str_ends_with($host, '.localhost');

        if (
            $scheme !== 'https'
            && !(
                $scheme === 'http'
                && $isLocalhost
            )
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: 'allowed_origins',
                problem: 'must only contain https origins (http is accepted for localhost alone)',
                value: $origin,
                suggestion: 'Serve passkey pages over https; browsers refuse WebAuthn on plain http anywhere but localhost',
            );
        }

        if (
            $host !== $relyingPartyId
            && !str_ends_with($host, '.' . $relyingPartyId)
        ) {
            throw PasskeyConfigurationException::invalidSetting(
                key: 'allowed_origins',
                problem: "must only contain origins on the relying party id '$relyingPartyId' or its subdomains",
                value: $origin,
                suggestion: 'Remove the origin, or change authentication-passkey.relying_party.id to a domain that covers it',
            );
        }

        // Browsers leave the scheme's default port out of an origin, so drop it here too.
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = ($uri->getPort() !== null && $uri->getPort() !== $defaultPort)
            ? ':' . $uri->getPort()
            : '';

        return $scheme . '://' . $host . $port;
    }
}
