<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Mail\Config\MailConfig;
use Marko\Mail\Exceptions\MailException;
use Time\Duration;

readonly class SmtpConfig
{
    private const array ENCRYPTION_MODES = ['ssl', 'tls', 'none'];

    private const array AUTH_MODES = ['login', 'plain'];

    public function __construct(
        private MailConfig $mailConfig,
    ) {}

    /**
     * @throws MailException
     */
    public function host(): string
    {
        $config = $this->config();

        if (!array_key_exists('host', $config)) {
            throw MailException::missingRequiredSmtpKey('host');
        }

        return $config['host'];
    }

    /**
     * @throws MailException
     */
    public function port(): int
    {
        $config = $this->config();

        if (!array_key_exists('port', $config)) {
            throw MailException::missingRequiredSmtpKey('port');
        }

        return $config['port'];
    }

    /**
     * The encryption mode: 'ssl' (implicit TLS), 'tls' (STARTTLS) or 'none'. Matching is case-insensitive and
     * the value is returned in lower case; any other value throws rather than silently falling back to plain text.
     *
     * @throws MailException
     */
    public function encryption(): string
    {
        $config = $this->config();

        if (!array_key_exists('encryption', $config)) {
            throw MailException::missingRequiredSmtpKey('encryption');
        }

        $encryption = $config['encryption'];

        $normalized = is_string($encryption) ? strtolower($encryption) : $encryption;

        if (!in_array($normalized, self::ENCRYPTION_MODES, true)) {
            throw MailException::invalidSmtpValue(
                key: 'encryption',
                value: $encryption,
                allowed: self::ENCRYPTION_MODES,
            );
        }

        return $normalized;
    }

    /**
     * username and password are intentionally nullable — null means no-auth SMTP.
     * They MUST NOT throw when absent; a missing key is treated as null here.
     */
    public function username(): ?string
    {
        return $this->config()['username'] ?? null;
    }

    /**
     * username and password are intentionally nullable — null means no-auth SMTP.
     * They MUST NOT throw when absent; a missing key is treated as null here.
     */
    public function password(): ?string
    {
        return $this->config()['password'] ?? null;
    }

    /**
     * @throws InvalidDurationException|MailException
     */
    public function timeout(): Duration
    {
        $config = $this->config();

        if (!array_key_exists('timeout', $config)) {
            throw MailException::missingRequiredSmtpKey('timeout');
        }

        return Durations::ofSeconds($config['timeout'], 'mail.smtp.timeout');
    }

    /**
     * The SMTP auth mode: 'login' or 'plain', in any case. Any other value (including a non-string)
     * throws rather than silently skipping authentication.
     *
     * @throws MailException
     */
    public function authMode(): string
    {
        $config = $this->config();

        if (!array_key_exists('auth_mode', $config)) {
            throw MailException::missingRequiredSmtpKey('auth_mode');
        }

        $authMode = $config['auth_mode'];

        if (
            !is_string($authMode)
            || !in_array(strtolower($authMode), self::AUTH_MODES, true)
        ) {
            throw MailException::invalidSmtpValue(key: 'auth_mode', value: $authMode, allowed: self::AUTH_MODES);
        }

        return $authMode;
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return $this->mailConfig->driverConfig('smtp');
    }
}
