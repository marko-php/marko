<?php

declare(strict_types=1);

use Marko\Testing\Fake\FakeClock;
use Psr\Clock\ClockInterface;

return [
    'bindings' => [
        ClockInterface::class => FakeClock::class,
    ],
];
