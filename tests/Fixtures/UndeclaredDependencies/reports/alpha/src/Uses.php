<?php

declare(strict_types=1);

namespace Marko\Alpha;

use Marko\Beta\Thing;
use Psr\Clock\ClockInterface;

class Uses
{
    public function __construct(
        public Thing $thing,
        public ClockInterface $clock,
    ) {}
}
