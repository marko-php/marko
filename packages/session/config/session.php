<?php

declare(strict_types=1);

return [
    'lifetime' => 120, // minutes
    'expire_on_close' => false,
    'path' => 'storage/sessions', // relative to the project root; never inside public/

    // Cookie configuration
    'cookie' => [
        'name' => 'marko_session',
        'path' => '/',
        'domain' => '',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'lax',
    ],

    // Garbage collection
    'gc_probability' => 2,
    'gc_divisor' => 100,
];
