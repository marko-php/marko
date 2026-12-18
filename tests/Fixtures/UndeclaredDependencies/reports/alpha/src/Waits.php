<?php

declare(strict_types=1);

namespace Marko\Alpha;

use function Amp\delay;

class Waits
{
    public function wait(): void
    {
        delay(1.0);
        strlen('x');
        helperThatNobodyDefines();
    }
}
