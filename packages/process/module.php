<?php

declare(strict_types=1);

use Marko\Process\ProcessRunnerInterface;
use Marko\Process\ProcOpenProcessRunner;

return [
    'bindings' => [
        ProcessRunnerInterface::class => ProcOpenProcessRunner::class,
    ],
];
