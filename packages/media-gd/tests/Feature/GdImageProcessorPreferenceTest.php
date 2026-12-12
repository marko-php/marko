<?php

declare(strict_types=1);

namespace Marko\MediaGd\Tests\Feature;

use Marko\Core\Application;
use Marko\Media\Contracts\ImageProcessorInterface;
use Marko\MediaGd\Driver\GdImageProcessor;
use ReflectionProperty;

/**
 * Build a project whose vendor/marko/* link to this monorepo, with an app module
 * holding the given classes (one class per file), so the real module.php files run.
 *
 * @param array<string, string> $classes Class name => class body
 * @return array{base: string, namespace: string}
 */
function gdPreferenceProject(
    array $classes,
): array {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-gd-preference-' . bin2hex(random_bytes(6));
    $namespace = 'GdPreference' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir("$base/app/shop/src", 0755, true);

    foreach (['core', 'clock', 'config', 'database', 'filesystem', 'validation', 'media', 'media-gd'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/media-gd.php",
        "<?php\n\nreturn ['max_pixels' => 5000, 'max_dimension' => 100];\n",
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
 * Delete a project built by gdPreferenceProject(). Symlinks are unlinked, never followed.
 */
function gdPreferenceCleanup(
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
            gdPreferenceCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * @return array{int, int} maxPixels and maxDimension of a processor
 */
function gdPreferenceLimits(
    GdImageProcessor $processor,
): array {
    return [
        new ReflectionProperty(GdImageProcessor::class, 'maxPixels')->getValue($processor),
        new ReflectionProperty(GdImageProcessor::class, 'maxDimension')->getValue($processor),
    ];
}

describe('GdImageProcessor resolution', function (): void {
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
            gdPreferenceCleanup($this->base);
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

    it('gives a class that replaces GdImageProcessor the configured limits', function (): void {
        $project = gdPreferenceProject([
            'LoggedProcessor' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\MediaGd\Driver\GdImageProcessor;

                #[Preference(replaces: GdImageProcessor::class)]
                class LoggedProcessor extends GdImageProcessor {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $processor = $this->app->container->get(GdImageProcessor::class);

        expect($processor)->toBeInstanceOf($project['namespace'] . '\LoggedProcessor')
            ->and(gdPreferenceLimits($processor))->toBe([5000, 100]);
    })->skip(!extension_loaded('gd'), 'GD extension not available');

    it('uses the Preference of GdImageProcessor for ImageProcessorInterface', function (): void {
        $project = gdPreferenceProject([
            'LoggedProcessor' => <<<'PHP'
                use Marko\Core\Attributes\Preference;
                use Marko\MediaGd\Driver\GdImageProcessor;

                #[Preference(replaces: GdImageProcessor::class)]
                class LoggedProcessor extends GdImageProcessor {}
                PHP,
        ]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $processor = $this->app->container->get(ImageProcessorInterface::class);

        expect($processor)->toBeInstanceOf($project['namespace'] . '\LoggedProcessor')
            ->and(gdPreferenceLimits($processor))->toBe([5000, 100]);
    })->skip(!extension_loaded('gd'), 'GD extension not available');

    it('builds GdImageProcessor with the configured limits', function (): void {
        $project = gdPreferenceProject([]);
        $this->base = $project['base'];
        $this->app = Application::boot($this->base);

        $byClass = $this->app->container->get(GdImageProcessor::class);
        $byInterface = $this->app->container->get(ImageProcessorInterface::class);

        expect($byClass)->toBeInstanceOf(GdImageProcessor::class)
            ->and(gdPreferenceLimits($byClass))->toBe([5000, 100])
            ->and($byInterface)->toBeInstanceOf(GdImageProcessor::class)
            ->and(gdPreferenceLimits($byInterface))->toBe([5000, 100]);
    })->skip(!extension_loaded('gd'), 'GD extension not available');
});
