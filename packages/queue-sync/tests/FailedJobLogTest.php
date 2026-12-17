<?php

declare(strict_types=1);

namespace Marko\Queue\Sync\Tests;

use Marko\Core\Application;
use Marko\Queue\Exceptions\JobFailedException;
use Marko\Routing\Http\Request;
use Throwable;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module whose controller
 * pushes a job that throws onto the sync queue, so the real module.php and config files run.
 *
 * @param string $message Message of the exception the job throws; make it unique to count it
 * @return string Project base path
 */
function failedJobLogProject(
    string $message,
): string {
    $root = dirname(__DIR__, 3);
    $id = bin2hex(random_bytes(6));
    $namespace = "FailedJobLog$id";
    $base = sys_get_temp_dir() . "/marko-failed-job-log-$id";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach ([
        'core',
        'config',
        'clock',
        'errors',
        'routing',
        'log',
        'log-file',
        'encryption',
        'encryption-openssl',
        'queue',
        'queue-sync',
    ] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/routing.php",
        '<?php return ' . var_export(['signing' => ['key' => str_repeat('k', 32)]], true) . ';',
    );

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));

    file_put_contents("$base/app/shop/src/FailingJob.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Queue\\Job;
        use RuntimeException;

        class FailingJob extends Job
        {
            public function handle(): void
            {
                throw new RuntimeException('$message');
            }
        }
        PHP);

    file_put_contents("$base/app/shop/src/ShopController.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Queue\\QueueInterface;
        use Marko\\Routing\\Attributes\\Get;
        use Marko\\Routing\\Http\\Response;

        class ShopController
        {
            public function __construct(
                private QueueInterface \$queue,
            ) {}

            #[Get('/boom')]
            public function boom(): Response
            {
                \$this->queue->push(new FailingJob());

                return new Response('queued');
            }
        }
        PHP);

    return $base;
}

/**
 * Delete a project built by failedJobLogProject(). Symlinks are unlinked, never followed.
 */
function failedJobLogCleanup(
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
            failedJobLogCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * The number of lines in the project's log directory that name the message.
 */
function failedJobLogRecordCount(
    string $base,
    string $message,
): int {
    $count = 0;

    foreach (glob("$base/storage/logs/*.log") ?: [] as $file) {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_contains($line, $message)) {
                $count++;
            }
        }
    }

    return $count;
}

describe('a failed job on the sync queue during a request', function (): void {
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
            'LOG_UNHANDLED_EXCEPTIONS',
            'ENCRYPTION_KEY',
        ] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $key = base64_encode(str_repeat('k', 32));
        $_ENV['ENCRYPTION_KEY'] = $key;
        putenv("ENCRYPTION_KEY=$key");

        $this->base = null;
        $this->app = null;
    });

    afterEach(function (): void {
        $this->app?->shutdown();

        if ($this->base !== null) {
            failedJobLogCleanup($this->base);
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

    it('makes one record when a job fails on the sync queue during a request', function (): void {
        $message = 'job-failed-' . bin2hex(random_bytes(8));
        $this->base = failedJobLogProject($message);
        $this->app = Application::boot($this->base);
        $thrown = null;

        try {
            $this->app->router->handle(new Request(server: [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/boom',
                'REMOTE_ADDR' => '10.0.0.1',
                'HTTP_HOST' => 'shop.example',
            ]));
        } catch (Throwable $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBeInstanceOf(JobFailedException::class)
            ->and(failedJobLogRecordCount($this->base, $message))->toBe(1);
    });
});
