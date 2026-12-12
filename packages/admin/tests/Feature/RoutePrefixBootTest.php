<?php

declare(strict_types=1);

namespace Marko\Admin\Tests\Feature;

use Marko\Admin\Exceptions\InvalidAdminConfigException;
use Marko\Core\Application;
use RuntimeException;
use Throwable;

/**
 * Build a project whose vendor/marko links the real admin, config, core and routing packages
 * and whose config/admin.php sets the given route prefix.
 */
function routePrefixBootProject(
    string $prefix,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-admin-prefix-boot-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['admin', 'config', 'core', 'routing'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/admin.php",
        "<?php\n\nreturn ['route_prefix' => " . var_export($prefix, true) . ", 'name' => 'Admin'];\n",
    );

    return $base;
}

/**
 * Delete a project built by routePrefixBootProject(). Symlinks are unlinked, never followed.
 */
function routePrefixBootCleanup(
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
            routePrefixBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Boot a live app for the project (as discovery:cache does) and return the exception the boot throws.
 */
function routePrefixBootFailure(
    string $base,
): Throwable {
    $app = new Application(
        vendorPath: "$base/vendor",
        modulesPath: "$base/modules",
        appPath: "$base/app",
    );

    try {
        $app->initialize(false);
    } catch (Throwable $exception) {
        return $exception;
    } finally {
        // A failed boot leaves the bootstrap error handler installed for the uncaught exception
        $app->bootstrapErrorHandler->unregister();
    }

    throw new RuntimeException('The boot did not throw');
}

describe('admin route prefix at boot', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
    });

    afterEach(function (): void {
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

        if ($this->base !== null) {
            routePrefixBootCleanup($this->base);
        }
    });

    it('fails the boot when the prefix is a single slash', function (): void {
        $this->base = routePrefixBootProject('/');

        $exception = routePrefixBootFailure($this->base);

        expect($exception)->toBeInstanceOf(InvalidAdminConfigException::class)
            ->and($exception->getMessage())->toContain("got: '/'");
    });
});
