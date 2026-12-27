<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Tests\Worker;

use Marko\Core\Application;

use function Marko\Roadrunner\Tests\inProcessHarnessFixturePath;
use function Marko\Roadrunner\Tests\removeFixtureDevelopmentStore;

use Marko\Roadrunner\Worker\ErrorDetailPolicy;

const ERROR_DETAIL_VARIABLES = ['APP_ENV', 'MARKO_ENV'];

/**
 * Sets (or, with null, clears) a variable in both $_ENV and the process
 * environment, because AppEnvironment reads $_ENV first and getenv() second.
 */
function setErrorDetailVariable(
    string $name,
    ?string $value,
): void {
    if ($value === null) {
        unset($_ENV[$name]);
        putenv($name);

        return;
    }

    $_ENV[$name] = $value;
    putenv("$name=$value");
}

/**
 * Boots the fixture app for real and asks the worker's policy, shutting the
 * app down before the answer is returned so a failed expectation cannot skip it.
 *
 * @param array<string, string> $variables
 */
function errorDetailsShown(
    array $variables,
): bool {
    foreach ($variables as $name => $value) {
        setErrorDetailVariable($name, $value);
    }

    $app = Application::boot(inProcessHarnessFixturePath());
    $showsDetails = ErrorDetailPolicy::forApplication($app)->showsDetails();
    $app->shutdown();
    removeFixtureDevelopmentStore();

    return $showsDetails;
}

describe('ErrorDetailPolicy', function (): void {
    /** @var array<string, string|null> $saved */
    $saved = [];

    beforeEach(function () use (&$saved): void {
        foreach (ERROR_DETAIL_VARIABLES as $name) {
            $saved[$name] = $_ENV[$name] ?? (getenv($name) === false ? null : getenv($name));
            setErrorDetailVariable($name, null);
        }
    });

    afterEach(function () use (&$saved): void {
        foreach (ERROR_DETAIL_VARIABLES as $name) {
            setErrorDetailVariable($name, $saved[$name]);
        }
    });

    it('shows error details for local, dev and development', function (string $environment): void {
        expect(errorDetailsShown(['APP_ENV' => $environment]))->toBeTrue();
    })->with(['local', 'dev', 'development']);

    it('hides error details when MARKO_ENV is production and APP_ENV is development', function (): void {
        expect(errorDetailsShown(['MARKO_ENV' => 'production', 'APP_ENV' => 'development']))->toBeFalse();
    });

    it('hides error details when no environment is set', function (): void {
        expect(errorDetailsShown([]))->toBeFalse();
    });

    it('hides error details for staging', function (): void {
        expect(errorDetailsShown(['APP_ENV' => 'staging']))->toBeFalse();
    });
});
