<?php

declare(strict_types=1);

use Marko\Process\ProcessRunnerInterface;

it('hides env and input from stack traces', function (): void {
    $parameters = (new ReflectionMethod(ProcessRunnerInterface::class, 'run'))->getParameters();
    $sensitive = [];

    foreach ($parameters as $parameter) {
        if ($parameter->getAttributes(SensitiveParameter::class) !== []) {
            $sensitive[] = $parameter->getName();
        }
    }

    expect($sensitive)->toBe(['env', 'input']);
});
