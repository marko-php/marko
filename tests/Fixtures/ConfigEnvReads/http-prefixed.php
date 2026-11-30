<?php

declare(strict_types=1);

// Request headers become HTTP_* variables under CGI. Env::string('HTTP_COMMENT') here must not be reported.

return [
    'a' => Env::float('HTTP_X', 1.0),
    'b' => Marko\Config\Env::string('HTTP_Y', 'y'),
    'c' => Env::list('HTTP_L', []),
    'd' => 'HTTP_Z',
    'e' => Env::string('SAFE_NAME', 'HTTP_Z'),
];
