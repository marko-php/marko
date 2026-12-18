<?php

declare(strict_types=1);

namespace Marko\Encryption\Tests\Feature\EmptyKeyBoot;

use Marko\Core\Application;
use Marko\Encryption\Config\EncryptionConfig;
use Marko\Encryption\Exceptions\EncryptionException;
use Marko\Encryption\HmacSigner;

/**
 * What the test changed, undone in afterEach: the environment, the application and the project.
 */
class EmptyKeyBootLedger
{
    /** @var array<string, array{0: mixed, 1: string|false}> */
    public static array $savedEnv = [];

    public static ?Application $app = null;

    public static ?string $base = null;
}

/**
 * Delete a project built by emptyKeyBootProject(). Symlinks are unlinked, never followed.
 */
function emptyKeyBootCleanup(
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
            emptyKeyBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * A project that links the monorepo packages and sets encryption.key in its own config file.
 */
function emptyKeyBootProject(
    ?string $key,
): string {
    $root = dirname(__DIR__, 3);
    $base = sys_get_temp_dir() . '/marko-encryption-empty-key-' . bin2hex(random_bytes(6));
    EmptyKeyBootLedger::$base = $base;

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['core', 'routing', 'config', 'encryption'] as $package) {
        symlink("$root/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/config/encryption.php", '<?php return ' . var_export(['key' => $key], true) . ';');

    return $base;
}

describe('an application with an empty encryption key', function (): void {
    beforeEach(function (): void {
        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $name) {
            EmptyKeyBootLedger::$savedEnv[$name] = [
                array_key_exists($name, $_ENV) ? $_ENV[$name] : null,
                getenv($name),
            ];
            unset($_ENV[$name]);
            putenv($name);
        }

        $_ENV['APP_ENV'] = 'production';
    });

    afterEach(function (): void {
        EmptyKeyBootLedger::$app?->shutdown();

        if (EmptyKeyBootLedger::$base !== null) {
            emptyKeyBootCleanup(EmptyKeyBootLedger::$base);
        }

        foreach (EmptyKeyBootLedger::$savedEnv as $name => [$env, $process]) {
            unset($_ENV[$name]);
            putenv($name);

            if ($env !== null) {
                $_ENV[$name] = $env;
            }

            if ($process !== false) {
                putenv("$name=$process");
            }
        }

        EmptyKeyBootLedger::$app = null;
        EmptyKeyBootLedger::$base = null;
        EmptyKeyBootLedger::$savedEnv = [];
    });

    it('boots an application with an empty encryption key and refuses to sign with it', function (
        ?string $key,
    ): void {
        $base = emptyKeyBootProject($key);
        $app = new Application(
            vendorPath: "$base/vendor",
            modulesPath: "$base/modules",
            appPath: "$base/app",
        );
        EmptyKeyBootLedger::$app = $app;

        $app->initialize(false);
        $config = $app->container->get(EncryptionConfig::class);

        expect($config->key)->toBe('')
            ->and(fn () => new HmacSigner($config, 'empty-key-boot')->sign('message'))
            ->toThrow(EncryptionException::class, 'empty encryption key');
    })->with([
        'an empty string' => [''],
        'null' => [null],
    ]);
});
