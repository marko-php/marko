<?php

declare(strict_types=1);

namespace Marko\Authentication\PasswordReset;

use DateTimeImmutable;
use JsonSerializable;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;

readonly class PasswordResetTokenRecord implements JsonSerializable
{
    public function __construct(
        #[Hidden] public string $tokenHash,
        public DateTimeImmutable $createdAt,
    ) {}

    /**
     * The record without the token hash, so it never reaches a response or a log.
     *
     * @throws HiddenPropertyException
     */
    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }
}
