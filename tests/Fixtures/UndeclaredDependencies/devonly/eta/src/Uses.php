<?php

declare(strict_types=1);

namespace Marko\Eta;

use Marko\Theta\Dev;
use Psr\Clock\ClockInterface;

class Uses
{
    public function __construct(
        public Dev $dev,
        public ClockInterface $clock,
    ) {}
}
