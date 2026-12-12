<?php

declare(strict_types=1);

namespace Marko\Filesystem\S3\Tests\Feature;

use Marko\Core\Application;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\S3\Filesystem\S3Filesystem;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @param array<string, array<string, string>> $disks Disk name => S3 disk settings (without the driver)
 * @return array{base: string, namespace: string}
 */
function s3PreferenceProject(
    array $classes,
    array $disks,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-s3-preference-' . bin2hex(random_bytes(6));
    $namespace = 'S3Preference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'config', 'filesystem', 'filesystem-s3'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $configured = [];

    foreach ($disks as $name => $settings) {
        $configured[$name] = ['driver' => 's3'] + $settings;
    }

    file_put_contents(
        "$base/config/filesystem.php",
        "<?php\n\nreturn " . var_export(['default' => array_key_first($disks), 'disks' => $configured], true) . ";\n",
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
 * Delete a project built by s3PreferenceProject(). Symlinks are unlinked, never followed.
 */
function s3PreferenceCleanup(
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
            s3PreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('S3 disk resolution', function (): void {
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
            s3PreferenceCleanup($this->base);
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

    it('builds the Preference of S3Filesystem for an s3 disk', function (): void {
        $project = s3PreferenceProject(
            [
                'CdnS3Filesystem' => <<<'PHP'
                    use Marko\Core\Attributes\Preference;
                    use Marko\Filesystem\S3\Filesystem\S3Filesystem;

                    #[Preference(replaces: S3Filesystem::class)]
                    readonly class CdnS3Filesystem extends S3Filesystem
                    {
                        public function url(
                            string $path,
                        ): string {
                            return 'https://cdn.example.com/' . ltrim($path, '/');
                        }
                    }
                    PHP,
            ],
            ['s3' => ['bucket' => 'bucket-one', 'region' => 'us-east-1', 'key' => 'key-one', 'secret' => 'secret-one']],
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $disk = $this->app->container->get(FilesystemManagerInterface::class)->disk('s3');

        expect($disk::class)->toBe($project['namespace'] . '\CdnS3Filesystem')
            ->and($disk->url('images/a.jpg'))->toBe('https://cdn.example.com/images/a.jpg');
    });

    it('passes each disk its own client and config when two s3 disks are configured', function (): void {
        $project = s3PreferenceProject(
            [
                'PlainS3Filesystem' => <<<'PHP'
                    use Marko\Core\Attributes\Preference;
                    use Marko\Filesystem\S3\Filesystem\S3Filesystem;

                    #[Preference(replaces: S3Filesystem::class)]
                    readonly class PlainS3Filesystem extends S3Filesystem {}
                    PHP,
            ],
            [
                'one' => ['bucket' => 'bucket-one', 'region' => 'us-east-1', 'key' => 'key-one', 'secret' => 'secret-one', 'prefix' => 'up-one'],
                'two' => ['bucket' => 'bucket-two', 'region' => 'us-east-1', 'key' => 'key-two', 'secret' => 'secret-two', 'prefix' => 'up-two'],
            ],
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $manager = $this->app->container->get(FilesystemManagerInterface::class);
        $replacement = $project['namespace'] . '\PlainS3Filesystem';

        $one = parse_url($manager->disk('one')->temporaryUrl('a.txt'));
        $two = parse_url($manager->disk('two')->temporaryUrl('a.txt'));

        expect($manager->disk('one')::class)->toBe($replacement)
            ->and($manager->disk('two')::class)->toBe($replacement)
            ->and($one['host'])->toStartWith('bucket-one.')
            ->and($one['path'])->toBe('/up-one/a.txt')
            ->and($one['query'])->toContain('X-Amz-Credential=key-one%2F')
            ->and($two['host'])->toStartWith('bucket-two.')
            ->and($two['path'])->toBe('/up-two/a.txt')
            ->and($two['query'])->toContain('X-Amz-Credential=key-two%2F');
    });

    it('builds S3Filesystem itself when no Preference replaces it', function (): void {
        $project = s3PreferenceProject(
            [],
            ['s3' => ['bucket' => 'bucket-one', 'region' => 'us-east-1', 'key' => 'key-one', 'secret' => 'secret-one']],
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $disk = $this->app->container->get(FilesystemManagerInterface::class)->disk('s3');

        expect($disk::class)->toBe(S3Filesystem::class);
    });
});
