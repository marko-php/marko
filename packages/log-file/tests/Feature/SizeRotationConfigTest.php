<?php

declare(strict_types=1);

namespace Marko\Log\File\Tests\Feature;

use Marko\Core\Application;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\File\Rotation\RotationStrategyInterface;
use Marko\Log\File\Rotation\SizeRotation;

/**
 * Build a project whose vendor/marko/* link to this monorepo, so the real module.php and config
 * files run. The app module binds the rotation strategy when asked to, as an app would.
 *
 * @param array<string, string> $classes Class name => class body, one class per file
 * @return string Project base path
 */
function sizeRotationProject(
    bool $bindSizeRotation = true,
    array $classes = [],
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-size-rotation-' . bin2hex(random_bytes(6));
    $namespace = 'SizeRotation' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/app/logging/src", 0755, true);

    foreach (['core', 'clock', 'config', 'log', 'log-file'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/app/logging/composer.json",
        json_encode([
            'name' => 'app/logging',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ], JSON_THROW_ON_ERROR),
    );

    $bindings = $bindSizeRotation
        ? '[\\' . RotationStrategyInterface::class . '::class => \\' . SizeRotation::class . '::class]'
        : '[]';

    file_put_contents(
        "$base/app/logging/module.php",
        "<?php\n\ndeclare(strict_types=1);\n\nreturn ['bindings' => $bindings];\n",
    );

    foreach ($classes as $name => $body) {
        file_put_contents(
            "$base/app/logging/src/$name.php",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
        );
    }

    return $base;
}

/**
 * Delete a project built by sizeRotationProject(). Symlinks are unlinked, never followed.
 */
function sizeRotationCleanup(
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
            sizeRotationCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Write short lines through the booted app's logger.
 */
function sizeRotationLog(
    Application $app,
    int $lines,
): void {
    $logger = $app->container->get(LoggerInterface::class);

    for ($i = 1; $i <= $lines; $i++) {
        $logger->info("Line $i");
    }
}

/**
 * @return list<string> File names in the log directory, sorted
 */
function sizeRotationFiles(
    string $base,
): array {
    $files = array_map(basename(...), glob("$base/storage/logs/*.log") ?: []);
    sort($files);

    return $files;
}

/**
 * Number of log lines over all files of the log directory.
 */
function sizeRotationLineCount(
    string $base,
): int {
    $count = 0;

    foreach (sizeRotationFiles($base) as $file) {
        $count += count(file("$base/storage/logs/$file", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }

    return $count;
}

describe('size rotation limit', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach ([
            'APP_ENV',
            'MARKO_ENV',
            'DISCOVERY_CACHE_ENABLED',
            'DISCOVERY_CACHE_PATH',
            'LOG_HANDLERS',
            'LOG_FORMATTER',
            'LOG_PATH',
            'LOG_LEVEL',
            'LOG_CHANNEL',
            'LOG_MAX_FILES',
            'LOG_MAX_FILE_SIZE',
        ] as $key) {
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
            sizeRotationCleanup($this->base);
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

    it('rotates at the size set by LOG_MAX_FILE_SIZE when size rotation is bound', function (): void {
        $this->base = sizeRotationProject();
        $_ENV['LOG_MAX_FILE_SIZE'] = '60';
        $this->app = Application::boot($this->base);

        sizeRotationLog($this->app, 20);

        expect(sizeRotationFiles($this->base))->toContain('app.log', 'app.1.log', 'app.2.log')
            ->and(sizeRotationLineCount($this->base))->toBe(20);
    });

    it('rotates at 10 MB by default', function (): void {
        $tenMegabytes = 10 * 1024 * 1024;
        $this->base = sizeRotationProject();
        $this->app = Application::boot($this->base);

        mkdir("$this->base/storage/logs", 0700, true);
        $file = fopen("$this->base/storage/logs/app.log", 'w');
        ftruncate($file, $tenMegabytes - 1);

        sizeRotationLog($this->app, 1);

        expect(sizeRotationFiles($this->base))->toBe(['app.log']);

        ftruncate($file, $tenMegabytes);
        fclose($file);

        sizeRotationLog($this->app, 1);

        expect(sizeRotationFiles($this->base))->toBe(['app.1.log', 'app.log']);
    });

    it('keeps daily rotation as the default', function (): void {
        $this->base = sizeRotationProject(bindSizeRotation: false);
        $_ENV['LOG_MAX_FILE_SIZE'] = '60';
        $this->app = Application::boot($this->base);

        sizeRotationLog($this->app, 20);

        $files = sizeRotationFiles($this->base);

        expect($files)->toHaveCount(1)
            ->and($files[0])->toMatch('/^app-\d{4}-\d{2}-\d{2}\.log$/')
            ->and(sizeRotationLineCount($this->base))->toBe(20);
    });

    it('keeps the size a subclass passes to the SizeRotation constructor', function (): void {
        $this->base = sizeRotationProject(
            bindSizeRotation: false,
            classes: [
                'AppRotation' => <<<'PHP'
                    use Marko\Core\Attributes\Preference;
                    use Marko\Log\File\Rotation\DailyRotation;
                    use Marko\Log\File\Rotation\SizeRotation;

                    #[Preference(replaces: DailyRotation::class)]
                    readonly class AppRotation extends SizeRotation
                    {
                        public function __construct()
                        {
                            parent::__construct(maxSize: 100000);
                        }
                    }
                    PHP,
            ],
        );
        $_ENV['LOG_MAX_FILE_SIZE'] = '60';
        $this->app = Application::boot($this->base);

        sizeRotationLog($this->app, 20);

        expect(sizeRotationFiles($this->base))->toBe(['app.log'])
            ->and(sizeRotationLineCount($this->base))->toBe(20);
    });
});

/**
 * A log file of the given age in days, in the project's log directory.
 */
function sizeRotationSeed(
    string $base,
    string $name,
    int $daysOld,
): void {
    if (!is_dir("$base/storage/logs")) {
        mkdir("$base/storage/logs", 0700, true);
    }

    touch("$base/storage/logs/$name", time() - $daysOld * 86400);
}

describe('log file cleanup', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach ([
            'APP_ENV',
            'MARKO_ENV',
            'DISCOVERY_CACHE_ENABLED',
            'DISCOVERY_CACHE_PATH',
            'LOG_HANDLERS',
            'LOG_PATH',
            'LOG_CHANNEL',
            'LOG_MAX_FILES',
        ] as $key) {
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
            sizeRotationCleanup($this->base);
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

    it('keeps every file when max_files is 0', function (): void {
        $this->base = sizeRotationProject(bindSizeRotation: false);
        $_ENV['LOG_MAX_FILES'] = '0';
        sizeRotationSeed($this->base, 'app-2020-01-01.log', 2000);
        $this->app = Application::boot($this->base);

        sizeRotationLog($this->app, 1);

        expect(sizeRotationFiles($this->base))
            ->toHaveCount(2)
            ->toContain('app-2020-01-01.log');
    });

    it('deletes expired files in a booted app', function (): void {
        $this->base = sizeRotationProject(bindSizeRotation: false);
        sizeRotationSeed($this->base, 'app-2020-01-01.log', 31);
        sizeRotationSeed($this->base, 'app-2020-01-02.log', 29);
        $this->app = Application::boot($this->base);

        sizeRotationLog($this->app, 1);

        expect(sizeRotationFiles($this->base))
            ->toHaveCount(2)
            ->toContain('app-2020-01-02.log')
            ->not->toContain('app-2020-01-01.log');
    });
});
