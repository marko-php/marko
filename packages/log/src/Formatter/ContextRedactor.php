<?php

declare(strict_types=1);

namespace Marko\Log\Formatter;

use Marko\Log\LogRecord;

/**
 * Replaces the values of sensitive context keys with [redacted]. Shared by every formatter, so
 * 'log.redact_keys' masks the same keys whichever format is written.
 */
readonly class ContextRedactor
{
    public const string REDACTED = '[redacted]';

    public const array DEFAULT_KEYS = [
        'password',
        'password_confirmation',
        'token',
        'secret',
        'api_key',
        'authorization',
        'cookie',
    ];

    /**
     * Credential words that also match inside longer keys (access_token, clientSecret, X-Api-Key), but
     * only while the configured key list names them.
     */
    private const array CREDENTIAL_WORDS = [
        'password',
        'token',
        'secret',
        'apikey',
        'authorization',
        'cookie',
    ];

    /** @var array<string, true> */
    private array $keys;

    /** @var list<string> */
    private array $credentialWords;

    /**
     * Matching ignores case and separators ('-', '_', ' '), so rememberToken, remember_token and
     * Remember-Token are one key. A configured key matches a context key of the same name; a configured
     * credential word (password, token, secret, api_key, authorization, cookie) also matches any key
     * that contains it. Over-redaction is accepted: a key such as token_count is redacted too.
     *
     * @param list<string> $keys Context keys (case-insensitive, at any depth) whose values are replaced with [redacted]
     */
    public function __construct(
        array $keys = self::DEFAULT_KEYS,
    ) {
        $normalized = [];

        foreach ($keys as $key) {
            $normalized[$this->normalizeKey($key)] = true;
        }

        $this->keys = $normalized;
        $this->credentialWords = array_values(array_intersect(self::CREDENTIAL_WORDS, array_keys($normalized)));
    }

    /**
     * Redaction runs before interpolation, so a redacted key used as a {placeholder} is masked too.
     */
    public function redact(
        LogRecord $record,
    ): LogRecord {
        if (
            $this->keys === []
            || $record->context === []
        ) {
            return $record;
        }

        return new LogRecord(
            level: $record->level,
            message: $record->message,
            context: $this->redactArray($record->context),
            datetime: $record->datetime,
            channel: $record->channel,
        );
    }

    private function isSensitive(
        string $key,
    ): bool {
        $normalized = $this->normalizeKey($key);

        return isset($this->keys[$normalized])
            || array_any(
                $this->credentialWords,
                fn (string $word): bool => str_contains($normalized, $word),
            );
    }

    private function normalizeKey(
        string $key,
    ): string {
        return (string) preg_replace('/[\s_-]+/', '', strtolower($key));
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private function redactArray(
        array $values,
    ): array {
        foreach ($values as $key => $value) {
            if (
                is_string($key)
                && $this->isSensitive($key)
            ) {
                $values[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $values[$key] = $this->redactArray($value);
            }
        }

        return $values;
    }
}
