<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Process\ProcessRunnerInterface;
use Marko\Process\ProcOpenProcessRunner;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    use: function (Application $app): void {
        $runner = $app->container->get(ProcessRunnerInterface::class);

        $result = $runner->run([PHP_BINARY, '-r', 'fwrite(STDOUT, "out"); fwrite(STDERR, "err"); exit(2);']);

        expect($runner)->toBeInstanceOf(ProcOpenProcessRunner::class)
            ->and($result->stdout)->toBe('out')
            ->and($result->stderr)->toBe('err')
            ->and($result->exitCode)->toBe(2);
    },
);
