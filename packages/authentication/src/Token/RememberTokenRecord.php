<?php

declare(strict_types=1);

namespace Marko\Authentication\Token;

use DateTimeImmutable;
use JsonSerializable;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;

/**
 * One device's remember-me token, as RememberTokenStorageInterface stores it.
 *
 * The cookie carries "selector:validator". The selector finds the row; only
 * the SHA-256 hash of the validator is stored, so a leaked table cannot be
 * replayed as cookies. Each device that ticks "remember me" gets its own row,
 * so logging in or out on one device never touches another.
 */
readonly class RememberTokenRecord implements JsonSerializable
{
    public function __construct(
        public string $guard,
        public int|string $userId,
        public string $selector,
        #[Hidden] public string $validatorHash,
        public DateTimeImmutable $expiresAt,
        public ?string $userAgent = null,
    ) {}

    /**
     * The record without the validator hash, so it never reaches a response or a log.
     *
     * @throws HiddenPropertyException
     */
    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }
}
