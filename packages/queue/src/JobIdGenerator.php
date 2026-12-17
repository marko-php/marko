<?php

declare(strict_types=1);

namespace Marko\Queue;

use Marko\Core\Id\RandomUuidGenerator;
use Marko\Core\Id\UuidGeneratorInterface;
use Random\RandomException;

/**
 * Generates the id a queue driver gives a job when it is pushed: a random RFC 4122 version 4 UUID.
 *
 * Every driver that assigns its own ids (DatabaseQueue, RabbitmqQueue, RedisQueue) uses this one generator.
 * Replace it with a Preference to change the id format for all of them.
 */
class JobIdGenerator
{
    /**
     * Not promoted, so it stays null when a Preference's constructor does not call the parent one.
     */
    private ?UuidGeneratorInterface $uuidGenerator = null;

    public function __construct(
        ?UuidGeneratorInterface $uuidGenerator = null,
    ) {
        $this->uuidGenerator = $uuidGenerator ?? new RandomUuidGenerator();
    }

    /**
     * @throws RandomException When no source of randomness is available
     */
    public function generate(): string
    {
        return ($this->uuidGenerator ?? new RandomUuidGenerator())->generate();
    }
}
