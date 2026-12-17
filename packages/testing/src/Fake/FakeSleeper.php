<?php

declare(strict_types=1);

namespace Marko\Testing\Fake;

use DateMalformedStringException;
use Marko\Core\Sleep\SleeperInterface;
use Marko\Testing\Exceptions\AssertionFailedException;
use Marko\Testing\Http\AssertionCounter;

/**
 * Records sleeps instead of pausing, so tests assert the waits code makes
 * through Marko\Core\Sleep\SleeperInterface (transaction() retry backoff,
 * Lock::block() retries) without waiting for them.
 */
class FakeSleeper implements SleeperInterface
{
    /** @var list<int> Milliseconds, in the order requested */
    public array $sleeps = [];

    public function __construct(
        private readonly ?FakeClock $clock = null,
    ) {}

    /**
     * Use this one for code that waits for a deadline on the clock, such as
     * Lock::block(). With the plain sleeper such code never ends, because the
     * clock stands still.
     */
    public static function advancing(
        FakeClock $clock,
    ): self {
        return new self($clock);
    }

    /**
     * @throws DateMalformedStringException
     */
    public function sleep(
        int $milliseconds,
    ): void {
        $this->sleeps[] = $milliseconds;

        if (
            $this->clock !== null
            && $milliseconds > 0
        ) {
            $this->clock->travel("+$milliseconds milliseconds");
        }
    }

    public function clear(): void
    {
        $this->sleeps = [];
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertSlept(
        int ...$milliseconds,
    ): void {
        $expected = array_values($milliseconds);

        if ($expected === $this->sleeps) {
            AssertionCounter::passed();

            return;
        }

        $expectedText = $this->format($expected);
        $actualText = $this->format($this->sleeps);

        throw new AssertionFailedException(
            message: "Expected sleeps of $expectedText ms but slept $actualText ms.",
            context: "Expected: $expectedText, Actual: $actualText",
            suggestion: 'Each wait sleeps once: transaction() after a failed attempt and before the next one, Lock::block() between acquire attempts.',
        );
    }

    /**
     * @throws AssertionFailedException
     */
    public function assertNotSlept(): void
    {
        if ($this->sleeps === []) {
            AssertionCounter::passed();

            return;
        }

        $actualText = $this->format($this->sleeps);

        throw new AssertionFailedException(
            message: "Expected no sleeps but slept $actualText ms.",
            context: "Actual: $actualText",
            suggestion: 'transaction() sleeps only between retries of the outermost transaction (attempts above 1); Lock::block() sleeps only while the lock is held elsewhere.',
        );
    }

    /**
     * @param list<int> $milliseconds
     */
    private function format(
        array $milliseconds,
    ): string {
        return '[' . implode(', ', $milliseconds) . ']';
    }
}
