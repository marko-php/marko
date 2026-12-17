<?php

declare(strict_types=1);

namespace Marko\ErrorsSimple\Tests\Feature;

use Marko\Core\Application;
use Marko\Errors\Contracts\ErrorHandlerInterface;
use Marko\ErrorsAdvanced\AdvancedErrorHandler;
use Marko\ErrorsSimple\SimpleErrorHandler;

/**
 * Build a project with only errors-simple linked into vendor/marko/*, and an app module holding
 * the given classes (one class per file), so the real module.php runs.
 *
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function errorsSimpleBootProject(
    array $classes = [],
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-errors-simple-boot-' . bin2hex(random_bytes(6));
    $namespace = 'ErrorsSimpleBoot' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'errors', 'errors-simple'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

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
 * Delete a project built by errorsSimpleBootProject(). Symlinks are unlinked, never followed.
 */
function errorsSimpleBootCleanup(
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
            errorsSimpleBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('errors-simple boot', function (): void {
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
            errorsSimpleBootCleanup($this->base);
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

    it('uses the simple handler when errors-advanced is not installed', function (): void {
        $this->base = errorsSimpleBootProject()['base'];
        $this->app = Application::boot($this->base);

        $handler = $this->app->container->get(ErrorHandlerInterface::class);

        expect(class_exists(AdvancedErrorHandler::class))->toBeTrue()
            ->and($handler)->toBeInstanceOf(SimpleErrorHandler::class);
    });

    it('lets another vendor package bind its own error handler', function (): void {
        $project = errorsSimpleBootProject();
        $this->base = $project['base'];
        $namespace = 'ErrorsSimpleVendor' . bin2hex(random_bytes(6));
        $package = "$this->base/vendor/acme/handler";
        mkdir("$package/src", 0755, true);
        file_put_contents(
            "$package/composer.json",
            json_encode([
                'name' => 'acme/handler',
                'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ], JSON_THROW_ON_ERROR),
        );
        file_put_contents(
            "$package/module.php",
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ['bindings' => ["
            . "Marko\\Errors\\Contracts\\ErrorHandlerInterface::class => $namespace\\VendorErrorHandler::class]];\n",
        );
        file_put_contents("$package/src/VendorErrorHandler.php", <<<PHP
            <?php

            declare(strict_types=1);

            namespace $namespace;

            use Marko\\Errors\\Contracts\\ErrorHandlerInterface;
            use Marko\\Errors\\ErrorReport;
            use Throwable;

            class VendorErrorHandler implements ErrorHandlerInterface
            {
                public static int \$registered = 0;

                public static int \$unregistered = 0;

                public function handle(ErrorReport \$report): void {}

                public function handleException(Throwable \$exception): void {}

                public function handleError(
                    int \$level,
                    string \$message,
                    string \$file,
                    int \$line,
                ): bool {
                    return false;
                }

                public function register(): void
                {
                    self::\$registered++;
                }

                public function unregister(): void
                {
                    self::\$unregistered++;
                }
            }
            PHP);
        // Nothing autoloads the temporary vendor/
        require_once "$package/src/VendorErrorHandler.php";
        $vendorHandler = "$namespace\\VendorErrorHandler";

        $this->app = Application::boot($this->base);
        $handler = $this->app->container->get(ErrorHandlerInterface::class);
        $registeredAtBoot = $vendorHandler::$registered;
        $this->app->shutdown();

        expect($handler)->toBeInstanceOf($vendorHandler)
            ->and($registeredAtBoot)->toBe(1)
            ->and($vendorHandler::$unregistered)->toBe(1);
    });

    it('runs a plugin on ErrorHandlerInterface once', function (): void {
        $project = errorsSimpleBootProject([
            'CountingErrorHandlerPlugin' => <<<'PHP'
                use Marko\Core\Attributes\Before;
                use Marko\Core\Attributes\Plugin;
                use Marko\Errors\Contracts\ErrorHandlerInterface;

                #[Plugin(target: ErrorHandlerInterface::class)]
                class CountingErrorHandlerPlugin
                {
                    public static int $unregistered = 0;

                    /** @noinspection PhpUnused - Invoked via reflection */
                    #[Before]
                    public function unregister(): void
                    {
                        self::$unregistered++;
                    }
                }
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);
        $counter = $project['namespace'] . '\CountingErrorHandlerPlugin';

        $this->app->container->get(ErrorHandlerInterface::class)->unregister();

        expect($counter::$unregistered)->toBe(1);
    });
});
