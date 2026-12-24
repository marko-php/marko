<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Exceptions\ModuleException;

require_once dirname(__DIR__, 4) . '/tests/Support/app-project.php';

/**
 * Guard: a boot from the discovery cache runs no discovery, but with marko/page-cache every boot
 * loads each class of the app's own modules. The check for a missing class runs there too, so a
 * class broken after the cache was written still stops the boot.
 */
it(
    'reports the missing class from an existing discovery cache when the page cache reads the classes of the app',
    function (): void {
        $keys = ['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'];
        $saved = [];

        foreach ($keys as $key) {
            $saved[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $_ENV['DISCOVERY_CACHE_ENABLED'] = '1';

        $id = bin2hex(random_bytes(6));
        $namespace = "PageCacheReports$id";
        $project = createIntegrationProject(['core', 'clock', 'config', 'routing', 'page-cache']);
        $module = "$project/app/reports";

        mkdir("$module/src", 0755, true);
        file_put_contents("$module/composer.json", json_encode([
            'name' => 'app/reports',
            'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
            'extra' => ['marko' => ['module' => true]],
        ]));
        file_put_contents(
            "$module/src/ReportBuilder.php",
            "<?php\n\nnamespace $namespace;\n\nclass ReportBuilder {}\n",
        );

        try {
            $first = Application::boot($project);
            $cache = runIntegrationCommand($first, 'discovery:cache');
            $first->shutdown();

            file_put_contents(
                "$module/src/ReportSummary.php",
                "<?php\n\nnamespace $namespace;\n\nuse Marko\\Nope\\Attributes\\Gone;\n\n#[Gone]\nclass ReportSummary {}\n",
            );

            $caught = null;

            try {
                Application::boot($project);
            } catch (ModuleException $e) {
                $caught = $e;
                // A failed boot leaves the bootstrap error handler installed, and boot() hides the app.
                restore_exception_handler();
                restore_error_handler();
            }

            expect($cache['exitCode'])->toBe(0)
                ->and($caught)->toBeInstanceOf(ModuleException::class)
                ->and($caught->getMessage())->toBe(
                    "Attribute class 'Marko\\Nope\\Attributes\\Gone' on class $namespace\\ReportSummary does not exist",
                );
        } finally {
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

            removeIntegrationProject($project);
        }
    },
);
