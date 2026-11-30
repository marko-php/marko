<?php

declare(strict_types=1);

namespace Marko\Queue\Database;

use Marko\Queue\Exceptions\SerializationException;

/**
 * A reserved row whose payload failed verification or is not a job. It carries the raw payload only as a string:
 * nothing that failed verification is ever unserialized.
 */
readonly class UndecodablePayload
{
    public function __construct(
        public string $id,
        public string $payload,
        public SerializationException $reason,
    ) {}
}
