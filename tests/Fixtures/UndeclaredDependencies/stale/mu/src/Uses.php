<?php

declare(strict_types=1);

namespace Marko\Mu;

use Marko\Nu\Needed;

class Uses
{
    public function __construct(
        public Needed $needed,
    ) {}
}
