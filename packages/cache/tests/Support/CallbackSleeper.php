<?php

declare(strict_types=1);

namespace Marko\Cache\Tests\Support;

use Closure;
use DateMalformedStringException;
use Marko\Testing\Fake\FakeClock;
use Marko\Testing\Fake\FakeSleeper;

/**
 * A FakeSleeper that runs a callback after each wait, to change the lock's
 * state mid-wait.
 */
class CallbackSleeper extends FakeSleeper
{
    public function __construct(
        FakeClock $clock,
        private readonly Closure $afterSleep,
    ) {
        parent::__construct($clock);
    }

    /**
     * @throws DateMalformedStringException
     */
    public function sleep(
        int $milliseconds,
    ): void {
        parent::sleep($milliseconds);

        ($this->afterSleep)(count($this->sleeps));
    }
}
