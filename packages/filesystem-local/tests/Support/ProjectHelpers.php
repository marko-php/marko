<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Tests\Support;

/**
 * Build a project whose vendor/marko/* link to this monorepo and whose config holds a
 * signing key and the host the test client uses, so the real module.php files and
 * routes run.
 *
 * @param array<string, array<string, mixed>> $disks The disks of config/filesystem.php
 * @param array<string, mixed> $routing Merged over the routing config of the project
 * @param array<string, string> $classes Class name => class body, one class per file, in the module app/shop
 * @param list<string> $packages More packages of this monorepo to link, for example 'security'
 * @return array{base: string, namespace: string}
 */
function temporaryUrlProject(
    array $disks = [],
    array $routing = [],
    array $classes = [],
    array $packages = [],
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-temporary-url-' . bin2hex(random_bytes(8));
    $namespace = 'TemporaryUrl' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    file_put_contents(
        "$base/app/shop/composer.json",
        json_encode([
            'name' => 'app/shop',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/shop/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    $linked = ['core', 'config', 'env', 'clock', 'routing', 'filesystem', 'filesystem-local', ...$packages];

    foreach ($linked as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/filesystem.php",
        '<?php return ' . var_export([
            'default' => 'private',
            'disks' => $disks + ['private' => [
                'driver' => 'local',
                'path' => 'storage/private',
                'signed_urls' => true,
            ]],
        ], true) . ';',
    );

    file_put_contents(
        "$base/config/routing.php",
        '<?php return ' . var_export(array_replace_recursive([
            'url' => 'https://localhost',
            'signing' => ['key' => str_repeat('k', 32)],
        ], $routing), true) . ';',
    );

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * Delete a project built by temporaryUrlProject(). Symlinks are unlinked, never followed.
 */
function temporaryUrlCleanup(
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
            temporaryUrlCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Take the variables that steer discovery and the environment out of this process, so a
 * booted project behaves like a fresh one. Hand the result to restoreDiscoveryEnvironment().
 *
 * @return array<string, array{0: mixed, 1: string|false}>
 */
function isolateDiscoveryEnvironment(): array
{
    $saved = [];

    foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
        $saved[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
        unset($_ENV[$key]);
        putenv($key);
    }

    return $saved;
}

/**
 * @param array<string, array{0: mixed, 1: string|false}> $saved What isolateDiscoveryEnvironment() returned
 */
function restoreDiscoveryEnvironment(
    array $saved,
): void {
    foreach ($saved as $key => [$env, $process]) {
        unset($_ENV[$key]);
        putenv($key);

        if ($env !== null) {
            $_ENV[$key] = $env;
        }

        if ($process !== false) {
            putenv("$key=$process");
        }
    }
}
