<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Tests\Feature;

use Marko\Core\Application;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Local\Filesystem\LocalFilesystem;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @param array<string, array<string, mixed>> $disks Disks added to the default local disk in config/filesystem.php
 * @return array{base: string, namespace: string}
 */
function localPreferenceProject(
    array $classes,
    array $disks = [],
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-local-preference-' . bin2hex(random_bytes(6));
    $namespace = 'LocalPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'config', 'filesystem', 'filesystem-local'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/filesystem.php",
        "<?php\n\nreturn ['default' => 'local', 'disks' => " . var_export(
            ['local' => ['driver' => 'local', 'path' => 'storage', 'public' => false]] + $disks,
            true,
        ) . "];\n",
    );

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

    return ['base' => $base, 'namespace' => $namespace];
}

/**
 * The documented example: a replacement that changes what a disk writes.
 *
 * @return array<string, string>
 */
function localPreferenceAuditedDisk(): array
{
    return [
        'AuditedLocalFilesystem' => <<<'PHP'
            use Marko\Core\Attributes\Preference;
            use Marko\Filesystem\Local\Filesystem\LocalFilesystem;

            #[Preference(replaces: LocalFilesystem::class)]
            readonly class AuditedLocalFilesystem extends LocalFilesystem
            {
                public function write(
                    string $path,
                    string $contents,
                    array $options = [],
                ): bool {
                    return parent::write($path, "audited: $contents", $options);
                }
            }
            PHP,
    ];
}

/**
 * Delete a project built by localPreferenceProject(). Symlinks are unlinked, never followed.
 */
function localPreferenceCleanup(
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
            localPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('local disk resolution', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            localPreferenceCleanup($this->base);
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

    it('builds the Preference of LocalFilesystem for a local disk', function (): void {
        $project = localPreferenceProject(localPreferenceAuditedDisk());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $disk = $this->app->container->get(FilesystemManagerInterface::class)->disk('local');
        $disk->write('note.txt', 'hello');

        expect($disk::class)->toBe($project['namespace'] . '\AuditedLocalFilesystem')
            ->and(file_get_contents($this->base . '/storage/note.txt'))->toBe('audited: hello');
    });

    it('still passes each disk its own path and visibility when two local disks are configured', function (): void {
        $project = localPreferenceProject(localPreferenceAuditedDisk(), [
            'private_files' => ['driver' => 'local', 'path' => 'storage/one'],
            'public_files' => ['driver' => 'local', 'path' => 'storage/two', 'public' => true],
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $manager = $this->app->container->get(FilesystemManagerInterface::class);
        $private = $manager->disk('private_files');
        $public = $manager->disk('public_files');

        $private->write('a.txt', 'one');
        $public->write('a.txt', 'two');

        $replacement = $project['namespace'] . '\AuditedLocalFilesystem';

        expect($private::class)->toBe($replacement)
            ->and($public::class)->toBe($replacement)
            ->and(file_get_contents($this->base . '/storage/one/a.txt'))->toBe('audited: one')
            ->and(file_get_contents($this->base . '/storage/two/a.txt'))->toBe('audited: two')
            ->and($private->visibility('a.txt'))->toBe('private')
            ->and($public->visibility('a.txt'))->toBe('public');
    });

    it('builds LocalFilesystem itself when no Preference replaces it', function (): void {
        $project = localPreferenceProject([]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $disk = $this->app->container->get(FilesystemManagerInterface::class)->disk('local');

        expect($disk::class)->toBe(LocalFilesystem::class);
    });
});
