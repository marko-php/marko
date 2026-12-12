<?php

declare(strict_types=1);

namespace Marko\Log\Stream\Tests\Feature;

use Marko\Core\Application;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\Stream\Handler\StreamLogHandler;
use ReflectionProperty;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module holding the
 * given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @param string $logConfig PHP array entries added to config/log.php
 * @return array{base: string, namespace: string}
 */
function streamPreferenceProject(
    array $classes,
    string $logConfig = '',
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-stream-preference-' . bin2hex(random_bytes(6));
    $namespace = 'StreamPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'config', 'log', 'log-stream'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/log.php",
        "<?php\n\nreturn [\n    'handlers' => ['stream'],\n    $logConfig\n];\n",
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
 * Delete a project built by streamPreferenceProject(). Symlinks are unlinked, never followed.
 */
function streamPreferenceCleanup(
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
            streamPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Fixture classes of a replacement that records messages instead of writing them.
 *
 * @return array<string, string> Class name => class body
 */
function streamPreferenceRecordingClasses(): array
{
    return [
        'Recorded' => <<<'PHP'
            class Recorded
            {
                /** @var list<string> */
                public static array $messages = [];
            }
            PHP,
        'AppStreamHandler' => <<<'PHP'
            use Marko\Core\Attributes\Preference;
            use Marko\Log\LogRecord;
            use Marko\Log\Stream\Handler\StreamLogHandler;

            #[Preference(replaces: StreamLogHandler::class)]
            readonly class AppStreamHandler extends StreamLogHandler
            {
                public function handle(
                    LogRecord $record,
                ): void {
                    Recorded::$messages[] = $record->message;
                }
            }
            PHP,
    ];
}

describe('StreamLogHandler Preference', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach ([
            'APP_ENV',
            'MARKO_ENV',
            'DISCOVERY_CACHE_ENABLED',
            'DISCOVERY_CACHE_PATH',
            'LOG_HANDLERS',
            'LOG_FORMATTER',
            'LOG_LEVEL',
            'LOG_CHANNEL',
            'LOG_STREAM_TARGET',
            'RR_MODE',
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
            streamPreferenceCleanup($this->base);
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

    it('uses the Preference of StreamLogHandler when stream is a configured handler', function (): void {
        $project = streamPreferenceProject(streamPreferenceRecordingClasses());
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $this->app->container->get(LoggerInterface::class)->info('Replaced');

        $recorded = $project['namespace'] . '\Recorded';

        expect($recorded::$messages)->toBe(['Replaced']);
    });

    it('uses the Preference of StreamLogHandler when the handler is resolved by name', function (): void {
        $project = streamPreferenceProject([
            'AppStreamHandler' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Log\Stream\Handler\StreamLogHandler;

                #[Preference(replaces: StreamLogHandler::class)]
                readonly class AppStreamHandler extends StreamLogHandler {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(StreamLogHandler::class))
            ->toBeInstanceOf($project['namespace'] . '\AppStreamHandler');
    });

    it('passes the configured stream and its name to a replaced handler', function (): void {
        $project = streamPreferenceProject(
            streamPreferenceRecordingClasses(),
            "'stream' => ['target' => 'php://stdout'],",
        );
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $handler = $this->app->container->get(StreamLogHandler::class);
        $stream = new ReflectionProperty(StreamLogHandler::class, 'stream')->getValue($handler);
        $name = new ReflectionProperty(StreamLogHandler::class, 'name')->getValue($handler);

        expect($handler)->toBeInstanceOf($project['namespace'] . '\AppStreamHandler')
            ->and($name)->toBe('php://stdout')
            ->and(stream_get_meta_data($stream)['uri'])->toBe('php://stdout');
    });
});
