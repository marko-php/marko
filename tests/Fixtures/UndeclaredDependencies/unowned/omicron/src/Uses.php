<?php

declare(strict_types=1);

namespace Marko\Omicron;

use Imagick;
use Marko\Omicron\Loose\Declared;
use Nowhere\Missing\Thing;

class Uses
{
    public function __construct(
        public Thing $thing,
        public Declared $declared,
        public ?Imagick $imagick = null,
    ) {}
}
