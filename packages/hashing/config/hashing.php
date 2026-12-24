<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    'default' => Env::string('HASH_DRIVER', 'bcrypt'),

    'hashers' => [
        'bcrypt' => [
            'cost' => Env::int('BCRYPT_COST', 12, Range::between(4, 31)),
        ],

        'argon2id' => [
            'memory' => Env::int('ARGON2_MEMORY', 65536, Range::atLeast(8)),
            'time' => Env::int('ARGON2_TIME', 4, Range::atLeast(1)),
            'threads' => Env::int('ARGON2_THREADS', 1, Range::atLeast(1)),
        ],
    ],
];
