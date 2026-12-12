<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Roadrunner\Binary\BinaryLocator;
use Marko\Roadrunner\Binary\BinaryLocatorInterface;
use Marko\Roadrunner\Exceptions\RoadRunnerException;
use Marko\Tests\PackageApps\PackageCase;

/*
 * The real use, serving an app through a running rr, needs the rr binary and a server.
 * packages/roadrunner/tests/Integration/EndToEndTest.php (group integration-services) covers it.
 * The project has neither rr nor vendor/bin/rr, and PATH points to a folder that does not exist,
 * so rr:serve has no binary to start.
 */
return new PackageCase(
    env: ['PATH' => '/nonexistent-marko-path'],
    use: function (Application $app): void {
        $locator = $app->container->get(BinaryLocatorInterface::class);

        $thrown = null;

        try {
            runIntegrationCommand($app, 'rr:serve', ['--no-interaction']);
        } catch (RoadRunnerException $exception) {
            $thrown = $exception;
        }

        expect($locator)->toBeInstanceOf(BinaryLocator::class)
            ->and($locator->locate())->toBeNull()
            ->and($thrown)->toBeInstanceOf(RoadRunnerException::class)
            ->and($thrown?->getMessage())->toBe('RoadRunner binary not found.')
            ->and($thrown?->getContext())->toBe("While starting the 'rr:serve' command")
            ->and($thrown?->getSuggestion())->toContain('./vendor/bin/rr get-binary')
            ->and(file_exists(getcwd() . '/.rr.yaml'))->toBeFalse();
    },
);
