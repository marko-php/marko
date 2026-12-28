<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests\Integration;

use function Marko\Roadrunner\Tests\inProcessHarnessFixturePath;
use function Marko\Roadrunner\Tests\locateRoadRunnerBinary;
use function Marko\Roadrunner\Tests\removeFixtureDevelopmentStore;
use function Marko\Roadrunner\Tests\roadRunnerSkipReason;
use function Marko\Roadrunner\Tests\roadRunnerUnavailable;

use Marko\Roadrunner\Tests\Support\RoadRunnerServerProcess;

it('shows the exception in the 500 body when APP_ENV is local', function (): void {
    // rr hands its own environment to the worker, so MARKO_ENV is set to an
    // empty value (counted as unset) to keep the shell from deciding the result.
    $server = new RoadRunnerServerProcess(
        (string) locateRoadRunnerBinary(),
        inProcessHarnessFixturePath(),
        ['APP_ENV' => 'local', 'MARKO_ENV' => ''],
    );

    try {
        $server->start();
        $response = $server->client()->get('/session/throw');
    } finally {
        $server->stop();

        removeFixtureDevelopmentStore();
    }

    expect($response->statusCode)->toBe(500)
        ->and($response->body)->toContain('RuntimeException')
        ->toContain('Simulated failure after session write, before normal completion');
})
    ->skip(fn (): bool => roadRunnerUnavailable(), roadRunnerSkipReason())
    ->group('integration-services');
