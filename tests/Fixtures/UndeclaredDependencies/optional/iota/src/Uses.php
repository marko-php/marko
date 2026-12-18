<?php

declare(strict_types=1);

namespace Marko\Iota;

use Marko\Kappa\Extra;
use Marko\Lambda\Other;

class Uses
{
    public function __construct(
        public ?Extra $extra = null,
        public ?Other $other = null,
    ) {}
}
