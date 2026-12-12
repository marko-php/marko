<?php

declare(strict_types=1);

namespace Marko\Log\Tests\Feature;

use DateTimeImmutable;
use Marko\Core\Application;
use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\LogLevel;
use Marko\Log\LogRecord;
use Marko\Log\Tests\Fixtures\RecordingHandler;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module holding the
 * given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @param string $logConfig PHP array entries added to config/log.php
 * @return array{base: string, namespace: string}
 */
function logPreferenceProject(
    array $classes,
    string $logConfig = '',
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-log-preference-' . bin2hex(random_bytes(6));
    $namespace = 'LogPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'config', 'log'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    $handlerClass = var_export(RecordingHandler::class, true);
    file_put_contents(
        "$base/config/log.php",
        "<?php\n\nreturn [\n"
        . "    'handlers' => ['recording'],\n"
        . "    'handler_map' => ['recording' => $handlerClass],\n"
        . "    'formatter' => 'line',\n"
        . "    $logConfig\n"
        . "];\n",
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
 * Delete a project built by logPreferenceProject(). Symlinks are unlinked, never followed.
 */
function logPreferenceCleanup(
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
            logPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('log Preferences', function (): void {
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
            logPreferenceCleanup($this->base);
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

    it('uses the Preference of LineFormatter', function (): void {
        $project = logPreferenceProject([
            'AppLineFormatter' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Log\Formatter\LineFormatter;

                #[Preference(replaces: LineFormatter::class)]
                readonly class AppLineFormatter extends LineFormatter {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(LogFormatterInterface::class))
            ->toBeInstanceOf($project['namespace'] . '\AppLineFormatter');
    });

    it('uses the Preference of JsonFormatter when log.formatter is json', function (): void {
        $project = logPreferenceProject([
            'AppJsonFormatter' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Log\Formatter\JsonFormatter;

                #[Preference(replaces: JsonFormatter::class)]
                readonly class AppJsonFormatter extends JsonFormatter {}
                PHP,
        ], "'formatter' => 'json',");
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(LogFormatterInterface::class))
            ->toBeInstanceOf($project['namespace'] . '\AppJsonFormatter');
    });

    it('uses the Preference of Logger for LoggerInterface', function (): void {
        $project = logPreferenceProject([
            'AppLogger' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Log\Logger;

                #[Preference(replaces: Logger::class)]
                readonly class AppLogger extends Logger {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        expect($this->app->container->get(LoggerInterface::class))
            ->toBeInstanceOf($project['namespace'] . '\AppLogger');
    });

    it('passes the configured format and redact keys to a replaced formatter', function (): void {
        $project = logPreferenceProject([
            'AppLineFormatter' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Log\Formatter\LineFormatter;

                #[Preference(replaces: LineFormatter::class)]
                readonly class AppLineFormatter extends LineFormatter {}
                PHP,
        ], "'format' => '{datetime}|{level}|{message}|{context}', 'date_format' => 'Y', "
            . "'escape_newlines' => false, 'redact_keys' => ['ssn'],");
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $formatter = $this->app->container->get(LogFormatterInterface::class);
        $output = $formatter->format(new LogRecord(
            level: LogLevel::Info,
            message: "a\nb",
            context: ['ssn' => '1', 'password' => 'p'],
            datetime: new DateTimeImmutable('2026-03-04 05:06:07'),
            channel: 'app',
        ));

        expect($formatter)->toBeInstanceOf($project['namespace'] . '\AppLineFormatter')
            ->and($output)->toBe("2026|INFO|a\nb|{\"ssn\":\"[redacted]\",\"password\":\"p\"}\n");
    });

    it('passes the configured handlers, channel and level to a replaced Logger', function (): void {
        $project = logPreferenceProject([
            'AppLogger' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\Log\Logger;

                #[Preference(replaces: Logger::class)]
                readonly class AppLogger extends Logger {}
                PHP,
        ], "'level' => 'warning', 'channel' => 'shop',");
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $handler = new RecordingHandler();
        $this->app->container->instance(RecordingHandler::class, $handler);

        $logger = $this->app->container->get(LoggerInterface::class);
        $logger->info('Below threshold');
        $logger->warning('Kept');

        expect($logger)->toBeInstanceOf($project['namespace'] . '\AppLogger')
            ->and($handler->records)->toHaveCount(1)
            ->and($handler->records[0]->channel)->toBe('shop');
    });

    it('masks the default redact keys when the app configures none', function (): void {
        $project = logPreferenceProject([]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $output = $this->app->container->get(LogFormatterInterface::class)->format(new LogRecord(
            level: LogLevel::Info,
            message: 'Login',
            context: ['ssn' => '1', 'password' => 'p'],
            datetime: new DateTimeImmutable('2026-03-04 05:06:07'),
            channel: 'app',
        ));

        expect($output)
            ->toContain('"password":"[redacted]"')
            ->toContain('"ssn":"1"');
    });
});
