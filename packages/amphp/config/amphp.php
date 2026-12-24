<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'shutdown_timeout' => Env::int('AMPHP_SHUTDOWN_TIMEOUT', 30, Range::atLeast(0)),
    'channels' => Env::list('AMPHP_CHANNELS', []),
];
