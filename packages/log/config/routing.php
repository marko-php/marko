<?php

declare(strict_types=1);

use Marko\Log\Error\LogErrorReporter;

// Merged into marko/routing's config/routing.php: logs every unexpected exception that nothing
// handles during a request. Turn it off with LOG_UNHANDLED_EXCEPTIONS=false (see config/log.php).
return [
    'error_reporters' => [
        'log' => LogErrorReporter::class,
    ],
];
