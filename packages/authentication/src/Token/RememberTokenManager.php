<?php

declare(strict_types=1);

namespace Marko\Authentication\Token;

use DateTimeImmutable;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Psr\Clock\ClockInterface;
use Random\RandomException;
use Time\Duration;

class RememberTokenManager
{
    private const int DEFAULT_LIFETIME_MINUTES = 43200; // 30 days

    private Duration $lifetime;

    public function __construct(
        private readonly ClockInterface $clock,
        ?Duration $lifetime = null,
    ) {
        $this->lifetime = $lifetime ?? Duration::fromMinutes(self::DEFAULT_LIFETIME_MINUTES);
    }

    public function lifetime(): Duration
    {
        return $this->lifetime;
    }

    /**
     * @throws RandomException
     */
    public function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * A random, non-secret lookup key for a per-device token (the part before the colon in the cookie).
     *
     * @throws RandomException
     */
    public function generateSelector(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function hash(
        string $token,
    ): string {
        return hash('sha256', $token);
    }

    public function validate(
        string $token,
        string $storedHash,
    ): bool {
        return hash_equals($storedHash, $this->hash($token));
    }

    /**
     * When a token issued now stops being accepted.
     *
     * @throws InvalidDurationException
     */
    public function expiresAt(): DateTimeImmutable
    {
        return Durations::after($this->clock->now(), $this->lifetime);
    }

    /**
     * Whether a token with the given expiry is no longer accepted.
     */
    public function hasExpired(
        DateTimeImmutable $expiresAt,
    ): bool {
        return $expiresAt <= $this->clock->now();
    }

    /**
     * Time until the given expiry, rounded up to whole minutes and at least one, for the cookie lifetime.
     */
    public function timeUntil(
        DateTimeImmutable $expiresAt,
    ): Duration {
        $seconds = $expiresAt->getTimestamp() - $this->clock->now()->getTimestamp();

        return Duration::fromMinutes(max(1, (int) ceil($seconds / 60)));
    }

    /**
     * @throws InvalidDurationException
     */
    public function isExpired(
        DateTimeImmutable $createdAt,
    ): bool {
        $expiresAt = Durations::after($createdAt, $this->lifetime);

        return $expiresAt < $this->clock->now();
    }

    /**
     * @param array<int, array{hash: string, created_at: DateTimeImmutable}> $tokens
     * @return array<int, array{hash: string, created_at: DateTimeImmutable}>
     * @throws InvalidDurationException
     */
    public function filterExpired(
        array $tokens,
    ): array {
        return array_values(array_filter(
            $tokens,
            fn (array $token): bool => !$this->isExpired($token['created_at']),
        ));
    }
}
