<?php

declare(strict_types=1);

namespace Marko\Queue\Tests\Fixtures;

use Marko\Queue\Job;
use RuntimeException;
use Time\Duration;

/**
 * The class of the jobs in StoredJobPayloads. Its own properties are part of those payloads: do not rename
 * or retype them. The limits are set in the constructor, so a job that has them got them from the payload.
 */
class StoredJob extends Job
{
    public const string SUCCEEDS = 'succeeds';

    public const string THROWS = 'throws';

    public const string RELEASES = 'releases';

    /** @var list<string> The behaviour of every StoredJob handled since the last reset */
    public static array $handled = [];

    public function __construct(
        public string $behaviour,
    ) {
        $this->maxAttempts = 5;
        $this->backoff = [5, 30, 120];
        $this->timeout = 45;
    }

    public function handle(): void
    {
        self::$handled[] = $this->behaviour;

        if ($this->behaviour === self::THROWS) {
            throw new RuntimeException('Stored job failed');
        }

        if ($this->behaviour === self::RELEASES) {
            $this->release(Duration::fromSeconds(20));
        }
    }
}
