<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Process\ProcessRunnerInterface;
use Marko\Process\ProcOpenProcessRunner;

$module = require dirname(__DIR__) . '/module.php';

it('is bound to ProcessRunnerInterface', function () use ($module): void {
    $container = new Container();

    foreach ($module['bindings'] as $abstract => $concrete) {
        $container->bind($abstract, $concrete);
    }

    expect($container->get(ProcessRunnerInterface::class))->toBeInstanceOf(ProcOpenProcessRunner::class);
});
