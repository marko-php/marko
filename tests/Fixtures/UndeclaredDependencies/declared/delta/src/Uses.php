<?php

declare(strict_types=1);

namespace Marko\Delta;

use Marko\Epsilon\Direct;
use Marko\Zeta\Bundled;
use Psr\Clock\ClockInterface;

class Uses
{
    public function __construct(
        public Direct $direct,
        public Bundled $bundled,
        public ClockInterface $clock,
    ) {}
}
