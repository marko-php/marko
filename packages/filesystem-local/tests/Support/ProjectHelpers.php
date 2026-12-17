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

/**
 * Run code in a child process that boots a project built by temporaryUrlProject() while
 * marko/routing and marko/env are missing, as in an app that did not install them. The code
 * sees $base (the project path), $app (the booted application) and $manager (the filesystem manager). It runs in the
 * working directory of the project and gets 60 seconds.
 *
 * @param array<string, string|false> $environment Variables set for the child; false removes one
 * @return array{output: string, errors: string}
 */
function runWithoutRouting(
    string $base,
    string $code,
    array $environment = [],
): array {
    unlink($base . '/vendor/marko/routing');
    unlink($base . '/vendor/marko/env');
    $script = $base . '/child.php';
    file_put_contents($script, '<?php' . "\n\n" . 'declare(strict_types=1);' . "\n\n" . strtr(<<<'PHP'
        $loader = require ROOT_AUTOLOAD;
        // The test suites borrow the monorepo autoloader: take routing away from it.
        $loader->setPsr4('Marko\\Routing\\', []);

        $base = PROJECT_BASE;
        $app = Marko\Core\Application::boot($base);
        $manager = $app->container->get(Marko\Filesystem\Contracts\FilesystemManagerInterface::class);

        PHP, [
        'ROOT_AUTOLOAD' => var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
        'PROJECT_BASE' => var_export($base, true),
    ]) . $code);
    $environment = array_filter(
        [
            ...getenv(),
            'APP_ENV' => false,
            'MARKO_ENV' => false,
            'DISCOVERY_CACHE_ENABLED' => false,
            'DISCOVERY_CACHE_PATH' => false,
            ...$environment,
        ],
        static fn (mixed $value, string $name): bool => $value !== false
            && !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_BOTH,
    );
    $process = proc_open(
        [PHP_BINARY, $script],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $base,
        $environment,
    );
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $errors = '';
    $deadline = microtime(true) + 60;

    while (
        proc_get_status($process)['running']
        && microtime(true) < $deadline
    ) {
        $output .= (string) stream_get_contents($pipes[1]);
        $errors .= (string) stream_get_contents($pipes[2]);
        usleep(20_000);
    }

    if (proc_get_status($process)['running']) {
        proc_terminate($process);
    }

    $output .= (string) stream_get_contents($pipes[1]);
    $errors .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return ['output' => $output, 'errors' => $errors];
}
