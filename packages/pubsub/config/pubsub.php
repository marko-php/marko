<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'prefix' => Env::string('PUBSUB_PREFIX', 'marko:'),
];
