<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Feature;

use InvalidArgumentException;
use Marko\Core\Application;
use Marko\Validation\Contracts\ValidatorInterface;

const VALIDATOR_WIRING_PACKAGES = [
    'core',
    'routing',
    'validation',
];

const VALIDATOR_WIRING_ENV_KEYS = [
    'APP_ENV',
    'MARKO_ENV',
    'DISCOVERY_CACHE_ENABLED',
    'DISCOVERY_CACHE_PATH',
];

/**
 * Build a temporary project whose vendor/marko/* link to this monorepo, with an empty app directory.
 */
function validatorWiringProject(): string
{
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-validator-wiring-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/app", 0755, true);

    foreach (VALIDATOR_WIRING_PACKAGES as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    return $base;
}

/**
 * Delete a project built by validatorWiringProject(). Symlinks are unlinked, never followed.
 */
function validatorWiringCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            validatorWiringCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Boot the project and return the validator the container builds from the real module.php.
 */
function validatorWiringBoot(
    object $test,
): ValidatorInterface {
    $test->base = validatorWiringProject();
    $test->app = Application::boot($test->base);

    return $test->app->container->get(ValidatorInterface::class);
}

beforeEach(function (): void {
    $this->base = null;
    $this->app = null;
    $this->savedEnv = [];

    foreach (VALIDATOR_WIRING_ENV_KEYS as $key) {
        $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }
});

afterEach(function (): void {
    $this->app?->shutdown();

    if ($this->base !== null) {
        validatorWiringCleanup($this->base);
    }

    foreach ($this->savedEnv as $key => [$env, $process]) {
        unset($_ENV[$key]);
        putenv($key);

        if ($env !== null) {
            $_ENV[$key] = $env;
        }

        if ($process !== false) {
            putenv("$key=$process");
        }
    }
});

it('validates a regex rule containing a comma and a pipe through the booted validator', function (): void {
    $validator = validatorWiringBoot($this);
    $rules = ['code' => ['required', 'regex:/^(ab|c{2,3})$/']];

    expect($validator->passes(['code' => 'ccc'], $rules))->toBeTrue()
        ->and($validator->passes(['code' => 'ab'], $rules))->toBeTrue()
        ->and($validator->passes(['code' => 'cccc'], $rules))->toBeFalse();
});

it('applies custom messages and names failed rules through the booted validator', function (): void {
    $validator = validatorWiringBoot($this);

    $errors = $validator->validate(
        ['name' => 'abcdefgh'],
        ['name' => ['required', 'max:5'], 'email' => ['required']],
        [
            'max' => 'Shorten :field to :max characters.',
            'email' => ['required' => 'We need your email.'],
        ],
    );

    expect($errors->all())->toBe([
        'name' => ['Shorten name to 5 characters.'],
        'email' => ['We need your email.'],
    ])
        ->and($errors->failedRules('name'))->toBe(['max'])
        ->and($errors->failedRules('email'))->toBe(['required']);
});

it('throws for a field whose rules are null through the booted validator', function (): void {
    $validator = validatorWiringBoot($this);

    expect(fn () => $validator->passes(['code' => 'x'], ['code' => null]))
        ->toThrow(InvalidArgumentException::class, 'Invalid rules for the code field: ');
});
