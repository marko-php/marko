<?php

declare(strict_types=1);

namespace Marko\PageCache\Tests\Feature;

use Marko\Core\Application;
use Marko\PageCache\Exceptions\PageCacheException;
use RuntimeException;
use Throwable;

/**
 * Build a project whose vendor/marko links the real packages page-cache needs and whose
 * app/shop module has one cacheable route with the given tags.
 */
function cacheableTagBootProject(
    string $tags,
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-cacheable-tag-boot-' . bin2hex(random_bytes(6));
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir($src, 0755, true);

    foreach (['core', 'config', 'clock', 'routing', 'page-cache', 'page-cache-file'] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ['CacheableTagBoot\\' => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));

    file_put_contents("$src/ProductController.php", str_replace('__TAGS__', $tags, <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace CacheableTagBoot;

        use Marko\PageCache\Attributes\Cacheable;
        use Marko\Routing\Attributes\Get;
        use Marko\Routing\Http\Response;

        class ProductController
        {
            #[Get('/products/{id}')]
            #[Cacheable(ttlSeconds: 3600, tags: __TAGS__)]
            public function show(): Response
            {
                return Response::html('product');
            }
        }
        PHP));

    return $base;
}

/**
 * Delete a project built by cacheableTagBootProject(). Symlinks are unlinked, never followed.
 */
function cacheableTagBootCleanup(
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
            cacheableTagBootCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * Boot the project and return the exception the boot throws.
 */
function cacheableTagBootFailure(
    string $base,
): Throwable {
    $app = new Application(
        vendorPath: "$base/vendor",
        modulesPath: "$base/modules",
        appPath: "$base/app",
    );

    try {
        $app->initialize();
    } catch (Throwable $exception) {
        return $exception;
    } finally {
        // A failed boot leaves the bootstrap error handler installed for the uncaught exception
        $app->bootstrapErrorHandler->unregister();
    }

    throw new RuntimeException('The boot did not throw');
}

describe('a Cacheable tag at boot', function (): void {
    beforeEach(function (): void {
        $this->savedEnv = [];

        foreach (['APP_ENV', 'MARKO_ENV', 'DISCOVERY_CACHE_ENABLED', 'DISCOVERY_CACHE_PATH'] as $key) {
            $this->savedEnv[$key] = [array_key_exists($key, $_ENV) ? $_ENV[$key] : null, getenv($key)];
            unset($_ENV[$key]);
            putenv($key);
        }

        $_ENV['APP_ENV'] = 'production';
        $this->base = null;
    });

    afterEach(function (): void {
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

        if ($this->base !== null) {
            cacheableTagBootCleanup($this->base);
        }
    });

    it('fails at boot when a route\'s Cacheable tag contains a placeholder', function (): void {
        $this->base = cacheableTagBootProject("['product-{id}']");

        $exception = cacheableTagBootFailure($this->base);

        expect($exception)->toBeInstanceOf(PageCacheException::class)
            ->and($exception->getMessage())->toContain('product-{id}');
    });
});
