<?php

declare(strict_types=1);

use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Module\ModuleDiscovery;
use Marko\Core\Module\ModuleManifest;

// Helper function for recursive directory cleanup
function cleanupDirectory(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }

    $items = scandir($dir);
    foreach ($items as $item) {
        if (
            $item === '.'
            || $item === '..'
        ) {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            cleanupDirectory($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

// Helper to create a test module with composer.json and optional module.php
function createTestModule(
    string $path,
    string $name,
    string $version = '1.0.0',
    array $require = [],
    ?array $modulePhp = null,
    bool $isMarkoModule = true,
): void {
    mkdir($path, 0755, true);

    // Create composer.json (required)
    $composerData = [
        'name' => $name,
        'version' => $version,
    ];
    if (!empty($require)) {
        $composerData['require'] = $require;
    }
    // Add extra.marko.module: true by default to mark as Marko module
    if ($isMarkoModule) {
        $composerData['extra'] = [
            'marko' => [
                'module' => true,
            ],
        ];
    }
    file_put_contents($path . '/composer.json', json_encode($composerData, JSON_PRETTY_PRINT));

    // Create module.php (optional)
    if ($modulePhp !== null) {
        $modulePhpContent = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($modulePhp, true) . ";\n";
        file_put_contents($path . '/module.php', $modulePhpContent);
    }
}

// Helper to run app discovery, remove the directory, and return the exception it throws
function discoverInAppException(
    string $appDir,
): ?ModuleException {
    try {
        (new ModuleDiscovery(new ManifestParser()))->discoverInApp($appDir);

        return null;
    } catch (ModuleException $e) {
        return $e;
    } finally {
        cleanupDirectory($appDir);
    }
}

it('parses a module with composer.json into ModuleManifest object', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir, 'acme/blog');

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest)->toBeInstanceOf(ModuleManifest::class);

    cleanupDirectory($tempDir);
});

it('extracts module name from composer.json', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir, 'acme/blog');

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->name)->toBe('acme/blog');

    cleanupDirectory($tempDir);
});

it('extracts module version from composer.json', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir, 'acme/blog', '2.5.3');

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->version)->toBe('2.5.3');

    cleanupDirectory($tempDir);
});

it('works without module.php file using sensible defaults', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));

    // Create module with ONLY composer.json, no module.php
    createTestModule($tempDir, 'acme/minimal');

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    // All defaults should be applied
    expect($manifest->name)->toBe('acme/minimal')
        ->and($manifest->version)->toBe('1.0.0')
        ->and($manifest->enabled)->toBeTrue()
        ->and($manifest->after)->toBeEmpty()
        ->and($manifest->before)->toBeEmpty()
        ->and($manifest->bindings)->toBeEmpty();

    cleanupDirectory($tempDir);
});

it('extracts enabled state from module.php defaulting to true', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));

    // Test default (no module.php = enabled true)
    createTestModule($tempDir, 'acme/blog');

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->enabled)->toBeTrue();

    cleanupDirectory($tempDir);

    // Test explicit false
    $tempDir2 = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir2, 'acme/disabled', modulePhp: ['enabled' => false]);

    $manifest = $parser->parse($tempDir2);

    expect($manifest->enabled)->toBeFalse();

    cleanupDirectory($tempDir2);
});

it('extracts require dependencies from composer.json', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir, 'acme/blog', require: [
        'php' => '^8.5',
        'marko/core' => '^1.0',
        'marko/database' => '^1.0',
    ]);

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    // Should filter out php requirement
    expect($manifest->require)
        ->toBeArray()
        ->toHaveKey('marko/core')
        ->toHaveKey('marko/database')
        ->not->toHaveKey('php');

    cleanupDirectory($tempDir);
});

it('extracts sequence hints (after/before) from module.php', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir, 'acme/blog', modulePhp: [
        'sequence' => [
            'after' => ['marko/core', 'marko/database'],
            'before' => ['acme/admin'],
        ],
    ]);

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->after)
        ->toBeArray()
        ->toContain('marko/core')
        ->toContain('marko/database')
        ->and($manifest->before)
        ->toBeArray()
        ->toContain('acme/admin');

    cleanupDirectory($tempDir);
});

it('extracts bindings from module.php', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir, 'acme/blog', modulePhp: [
        'bindings' => [
            'Acme\Blog\Contracts\PostRepositoryInterface' => 'Acme\Blog\Repositories\PostRepository',
        ],
    ]);

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->bindings)
        ->toBeArray()
        ->toHaveKey('Acme\Blog\Contracts\PostRepositoryInterface')
        ->and($manifest->bindings['Acme\Blog\Contracts\PostRepositoryInterface'])
        ->toBe('Acme\Blog\Repositories\PostRepository');

    cleanupDirectory($tempDir);
});

it('throws ModuleException when composer.json is missing', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);
    // No composer.json created

    $parser = new ManifestParser();

    expect(fn () => $parser->parse($tempDir))->toThrow(ModuleException::class);

    cleanupDirectory($tempDir);
});

it('throws ModuleException when composer.json is invalid JSON', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);
    file_put_contents($tempDir . '/composer.json', '{ invalid json }');

    $parser = new ManifestParser();

    expect(fn () => $parser->parse($tempDir))->toThrow(ModuleException::class);

    cleanupDirectory($tempDir);
});

it('throws ModuleException when composer.json missing required name field', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);
    file_put_contents($tempDir . '/composer.json', json_encode(['version' => '1.0.0']));

    $parser = new ManifestParser();

    $exception = null;

    try {
        $parser->parse($tempDir);
    } catch (ModuleException $e) {
        $exception = $e;
    }

    cleanupDirectory($tempDir);

    expect($exception)->not->toBeNull()
        ->and($exception)->toBeInstanceOf(ModuleException::class)
        ->and($exception->getMessage())->toContain('name');
});

it('throws ModuleException when module.php has syntax errors', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);
    file_put_contents($tempDir . '/composer.json', json_encode(['name' => 'acme/blog']));
    file_put_contents(
        $tempDir . '/module.php',
        "<?php\nreturn [\n    'enabled' => true\n    // missing comma - syntax error\n    'bindings' => []\n];",
    );

    $parser = new ManifestParser();

    expect(fn () => $parser->parse($tempDir))->toThrow(ModuleException::class);

    cleanupDirectory($tempDir);
});

it('discovers modules in vendor directory two levels deep', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $vendorDir = $baseDir . '/vendor';

    // Create vendor/marko/core
    createTestModule($vendorDir . '/marko/core', 'marko/core');

    // Create vendor/acme/blog
    createTestModule($vendorDir . '/acme/blog', 'acme/blog');

    // Create a 3-levels-deep module that should NOT be discovered
    createTestModule($vendorDir . '/deep/nested/module', 'deep/nested');

    $discovery = new ModuleDiscovery(new ManifestParser());
    $modules = $discovery->discoverInVendor($vendorDir);

    $names = array_map(fn (ModuleManifest $m) => $m->name, $modules);

    expect($names)
        ->toContain('marko/core')
        ->toContain('acme/blog')
        ->not->toContain('deep/nested');

    cleanupDirectory($baseDir);
});

it('discovers modules in modules directory recursively', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $modulesDir = $baseDir . '/modules';

    // Create modules/custom-module
    createTestModule($modulesDir . '/custom-module', 'custom/module');

    // Create modules/company/internal-auth (nested)
    createTestModule($modulesDir . '/company/internal-auth', 'company/internal-auth');

    // Create modules/deep/nested/module (deeply nested)
    createTestModule($modulesDir . '/deep/nested/module', 'deep/nested/module');

    $discovery = new ModuleDiscovery(new ManifestParser());
    $modules = $discovery->discoverInModules($modulesDir);

    $names = array_map(fn (ModuleManifest $m) => $m->name, $modules);

    expect($names)
        ->toContain('custom/module')
        ->toContain('company/internal-auth')
        ->toContain('deep/nested/module');

    cleanupDirectory($baseDir);
});

it('discovers modules in app directory one level deep', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $appDir = $baseDir . '/app';

    // Create app/blog
    createTestModule($appDir . '/blog', 'app/blog');

    // Create app/admin
    createTestModule($appDir . '/admin', 'app/admin');

    // Create a nested module that should NOT be discovered (too deep)
    createTestModule($appDir . '/nested/module', 'app/nested/module');

    $discovery = new ModuleDiscovery(new ManifestParser());
    $modules = $discovery->discoverInApp($appDir);

    $names = array_map(fn (ModuleManifest $m) => $m->name, $modules);

    expect($names)
        ->toContain('app/blog')
        ->toContain('app/admin')
        ->not->toContain('app/nested/module');

    cleanupDirectory($baseDir);
});

it('skips directories without composer.json file', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $vendorDir = $baseDir . '/vendor';
    $appDir = $baseDir . '/app';

    // Create vendor/marko/core WITH composer.json and extra.marko.module
    createTestModule($vendorDir . '/marko/core', 'marko/core');

    // Create vendor/other/package WITHOUT composer.json (not a module)
    mkdir($vendorDir . '/other/package/src', 0755, true);
    file_put_contents($vendorDir . '/other/package/src/SomeClass.php', '<?php class SomeClass {}');

    // Create app/blog WITH composer.json and extra.marko.module
    createTestModule($appDir . '/blog', 'app/blog');

    // Create app/lib WITHOUT composer.json (not a module)
    mkdir($appDir . '/lib', 0755, true);
    file_put_contents($appDir . '/lib/helpers.php', '<?php // helpers');

    $discovery = new ModuleDiscovery(new ManifestParser());

    $vendorModules = $discovery->discoverInVendor($vendorDir);
    $appModules = $discovery->discoverInApp($appDir);

    expect($vendorModules)->toHaveCount(1)
        ->and($vendorModules[0]->name)->toBe('marko/core')
        ->and($appModules)->toHaveCount(1)
        ->and($appModules[0]->name)->toBe('app/blog');

    cleanupDirectory($baseDir);
});

it('skips packages without extra.marko.module marker', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $vendorDir = $baseDir . '/vendor';

    // Create a Marko module WITH extra.marko.module: true
    createTestModule($vendorDir . '/marko/core', 'marko/core');

    // Create a non-Marko package WITHOUT extra.marko (like latte/latte)
    createTestModule($vendorDir . '/latte/latte', 'latte/latte', '3.0.0', isMarkoModule: false);

    $discovery = new ModuleDiscovery(new ManifestParser());
    $modules = $discovery->discoverInVendor($vendorDir);

    $names = array_map(fn (ModuleManifest $m) => $m->name, $modules);

    expect($names)
        ->toContain('marko/core')
        ->not->toContain('latte/latte');

    cleanupDirectory($baseDir);
});

it('skips packages with extra.marko.module set to false', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $vendorDir = $baseDir . '/vendor';

    // Create a package with extra.marko.module: false (explicitly not a Marko module)
    mkdir($vendorDir . '/acme/package', 0755, true);
    file_put_contents(
        $vendorDir . '/acme/package/composer.json',
        json_encode([
            'name' => 'acme/package',
            'version' => '1.0.0',
            'extra' => [
                'marko' => [
                    'module' => false,
                ],
            ],
        ], JSON_PRETTY_PRINT),
    );

    $discovery = new ModuleDiscovery(new ManifestParser());
    $modules = $discovery->discoverInVendor($vendorDir);

    expect($modules)->toBeEmpty();

    cleanupDirectory($baseDir);
});

it('uses same detection rule for vendor, modules, and app directories', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $vendorDir = $baseDir . '/vendor';
    $modulesDir = $baseDir . '/modules';
    $appDir = $baseDir . '/app';

    // Create modules WITH extra.marko.module: true (should be discovered)
    createTestModule($vendorDir . '/marko/core', 'marko/core');
    createTestModule($modulesDir . '/custom/module', 'custom/module');
    createTestModule($appDir . '/blog', 'app/blog');

    // Create packages WITHOUT extra.marko (should NOT be discovered)
    createTestModule($vendorDir . '/other/lib', 'other/lib', isMarkoModule: false);
    createTestModule($modulesDir . '/legacy/code', 'legacy/code', isMarkoModule: false);
    createTestModule($appDir . '/tools', 'app/tools', isMarkoModule: false);

    $discovery = new ModuleDiscovery(new ManifestParser());

    $vendorModules = $discovery->discoverInVendor($vendorDir);
    $customModules = $discovery->discoverInModules($modulesDir);
    $appModules = $discovery->discoverInApp($appDir);

    // Only modules with extra.marko.module: true should be discovered
    expect($vendorModules)->toHaveCount(1)
        ->and($vendorModules[0]->name)->toBe('marko/core')
        ->and($customModules)->toHaveCount(1)
        ->and($customModules[0]->name)->toBe('custom/module')
        ->and($appModules)->toHaveCount(1)
        ->and($appModules[0]->name)->toBe('app/blog');

    cleanupDirectory($baseDir);
});

it('returns discovered modules with their source directory (vendor/modules/app)', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $vendorDir = $baseDir . '/vendor';
    $modulesDir = $baseDir . '/modules';
    $appDir = $baseDir . '/app';

    // Create vendor module
    createTestModule($vendorDir . '/marko/core', 'marko/core');

    // Create modules module
    createTestModule($modulesDir . '/custom/checkout', 'custom/checkout');

    // Create app module
    createTestModule($appDir . '/blog', 'app/blog');

    $discovery = new ModuleDiscovery(new ManifestParser());

    $vendorModules = $discovery->discoverInVendor($vendorDir);
    $customModules = $discovery->discoverInModules($modulesDir);
    $appModules = $discovery->discoverInApp($appDir);

    // Check all modules have correct source and path
    expect($vendorModules[0]->source)->toBe('vendor')
        ->and($vendorModules[0]->path)->toBe($vendorDir . '/marko/core')
        ->and($customModules[0]->source)->toBe('modules')
        ->and($customModules[0]->path)->toBe($modulesDir . '/custom/checkout')
        ->and($appModules[0]->source)->toBe('app')
        ->and($appModules[0]->path)->toBe($appDir . '/blog');

    cleanupDirectory($baseDir);
});

it('filters out php and extension requirements from dependencies', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir, 'acme/blog', require: [
        'php' => '^8.5',
        'ext-json' => '*',
        'ext-pdo' => '*',
        'lib-pcre' => '*',
        'marko/core' => '^1.0',
        'psr/container' => '^2.0',
    ]);

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->require)
        ->toHaveKey('marko/core')
        ->toHaveKey('psr/container')
        ->not->toHaveKey('php')
        ->not->toHaveKey('ext-json')
        ->not->toHaveKey('ext-pdo')
        ->not->toHaveKey('lib-pcre');

    cleanupDirectory($tempDir);
});

it('extracts psr-4 autoload configuration from composer.json into ModuleManifest', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    // Create composer.json with autoload.psr-4 configuration
    $composerData = [
        'name' => 'acme/blog',
        'version' => '1.0.0',
        'autoload' => [
            'psr-4' => [
                'Acme\\Blog\\' => 'src/',
            ],
        ],
    ];
    file_put_contents($tempDir . '/composer.json', json_encode($composerData, JSON_PRETTY_PRINT));

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->autoload)
        ->toBeArray()
        ->toHaveKey('Acme\\Blog\\')
        ->and($manifest->autoload['Acme\\Blog\\'])->toBe('src/');

    cleanupDirectory($tempDir);
});

it('stores autoload as empty array when composer.json has no autoload section', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    // Create composer.json WITHOUT autoload section
    $composerData = [
        'name' => 'acme/simple',
        'version' => '1.0.0',
    ];
    file_put_contents($tempDir . '/composer.json', json_encode($composerData, JSON_PRETTY_PRINT));

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->autoload)
        ->toBeArray()
        ->toBeEmpty();

    cleanupDirectory($tempDir);
});

it('extracts boot callback from module.php', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    // Create composer.json
    file_put_contents($tempDir . '/composer.json', json_encode(['name' => 'acme/bootable']));

    // Create module.php with boot callback (can't use var_export for closures)
    $modulePhpContent = <<<'PHP'
<?php

declare(strict_types=1);

return [
    'boot' => function ($container) {
        // Boot callback for testing
        $container->booted = true;
    },
];
PHP;
    file_put_contents($tempDir . '/module.php', $modulePhpContent);

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->boot)
        ->toBeInstanceOf(Closure::class);

    cleanupDirectory($tempDir);
});

it('defaults boot to null when not specified in module.php', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    createTestModule($tempDir, 'acme/no-boot');

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->boot)->toBeNull();

    cleanupDirectory($tempDir);
});

it('ModuleManifest exposes a globalMiddleware property defaulting to empty array', function (): void {
    $manifest = new ModuleManifest(
        name: 'acme/test',
        version: '1.0.0',
    );

    expect($manifest->globalMiddleware)
        ->toBeArray()
        ->toBeEmpty();
});

it('ModuleManifest defaults extra to an empty array when not specified', function (): void {
    $manifest = new ModuleManifest(
        name: 'acme/test',
        version: '1.0.0',
    );

    expect($manifest->extra)
        ->toBeArray()
        ->toBeEmpty();
});

it('ModuleDiscovery preserves the extra field when setting path and source', function (): void {
    $baseDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    $vendorDir = $baseDir . '/vendor';

    mkdir($vendorDir . '/marko/admin-panel-latte', 0755, true);
    $composerData = [
        'name' => 'marko/admin-panel-latte',
        'extra' => [
            'marko' => [
                'module' => true,
                'templates_for' => 'marko/admin-panel',
            ],
        ],
    ];
    file_put_contents(
        $vendorDir . '/marko/admin-panel-latte/composer.json',
        json_encode($composerData, JSON_PRETTY_PRINT),
    );

    $discovery = new ModuleDiscovery(new ManifestParser());
    $modules = $discovery->discoverInVendor($vendorDir);

    expect($modules)->toHaveCount(1)
        ->and($modules[0]->extra)->toBeArray()
        ->and($modules[0]->extra['marko']['templates_for'])->toBe('marko/admin-panel');

    cleanupDirectory($baseDir);
});

it('ManifestParser populates the extra field from composer.json data', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    $composerData = [
        'name' => 'marko/admin-panel-latte',
        'extra' => [
            'marko' => [
                'module' => true,
                'templates_for' => 'marko/admin-panel',
            ],
        ],
    ];
    file_put_contents($tempDir . '/composer.json', json_encode($composerData, JSON_PRETTY_PRINT));

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->extra)
        ->toBeArray()
        ->toHaveKey('marko')
        ->and($manifest->extra['marko']['templates_for'])->toBe('marko/admin-panel');

    cleanupDirectory($tempDir);
});

it('ModuleManifest exposes the extra array from composer.json', function (): void {
    $manifest = new ModuleManifest(
        name: 'acme/test',
        version: '1.0.0',
        extra: ['marko' => ['templates_for' => 'marko/admin-panel']],
    );

    expect($manifest->extra)
        ->toBeArray()
        ->toHaveKey('marko')
        ->and($manifest->extra['marko']['templates_for'])->toBe('marko/admin-panel');
});

it('ManifestParser reads globalMiddleware from module.php and passes it to ModuleManifest', function (): void {
    $tempDir = sys_get_temp_dir() . '/marko-test-' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);
    file_put_contents($tempDir . '/composer.json', json_encode(['name' => 'acme/test']));

    $modulePhpContent = <<<'PHP'
<?php

declare(strict_types=1);

return [
    'globalMiddleware' => [
        'Acme\Middleware\FirstMiddleware',
        ['class' => 'Acme\Middleware\SecondMiddleware', 'priority' => 25],
    ],
];
PHP;
    file_put_contents($tempDir . '/module.php', $modulePhpContent);

    $parser = new ManifestParser();
    $manifest = $parser->parse($tempDir);

    expect($manifest->globalMiddleware)
        ->toBeArray()
        ->toHaveCount(2)
        ->and($manifest->globalMiddleware[0])->toBe('Acme\Middleware\FirstMiddleware')
        ->and($manifest->globalMiddleware[1])->toBe(['class' => 'Acme\Middleware\SecondMiddleware', 'priority' => 25]);

    cleanupDirectory($tempDir);
});

it('declares a Marko module only when composer data sets extra.marko.module to true', function (): void {
    expect(ModuleDiscovery::declaresMarkoModule(['extra' => ['marko' => ['module' => true]]]))->toBeTrue()
        ->and(ModuleDiscovery::declaresMarkoModule(['extra' => ['marko' => ['module' => 'true']]]))->toBeFalse()
        ->and(ModuleDiscovery::declaresMarkoModule(['extra' => ['marko' => []]]))->toBeFalse()
        ->and(ModuleDiscovery::declaresMarkoModule(['name' => 'aws/aws-sdk-php']))->toBeFalse();
});

it('throws ModuleException when a module\'s composer.json exists but cannot be read', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-unreadable-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/blog', 0755, true);
    $composerPath = $appDir . '/blog/composer.json';
    file_put_contents($composerPath, '{"name": "app/blog", "extra": {"marko": {"module": true}}}');
    chmod($composerPath, 0000);
    $errors = [];
    set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
        $errors[] = $errstr;

        return true;
    });

    try {
        (new ModuleDiscovery(new ManifestParser()))->discoverInApp($appDir);
        $caught = null;
    } catch (ModuleException $e) {
        $caught = $e;
    } finally {
        restore_error_handler();
        chmod($composerPath, 0644);
        cleanupDirectory($appDir);
    }

    expect($caught)->toBeInstanceOf(ModuleException::class)
        ->and($caught->getMessage())->toContain('composer.json')
        ->and($caught->getContext())->toContain('Permission denied')
        ->and($caught->getPrevious())->toBeInstanceOf(StreamException::class)
        ->and($errors)->toBeEmpty();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');

it('throws ModuleException without raising a PHP error when a modules directory cannot be listed', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-unlistable-' . bin2hex(random_bytes(8));
    mkdir($appDir, 0755, true);
    chmod($appDir, 0000);
    $errors = [];
    set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
        $errors[] = $errstr;

        return true;
    });

    try {
        (new ModuleDiscovery(new ManifestParser()))->discoverInApp($appDir);
        $caught = null;
    } catch (ModuleException $e) {
        $caught = $e;
    } finally {
        restore_error_handler();
        chmod($appDir, 0755);
        rmdir($appDir);
    }

    expect($caught)->toBeInstanceOf(ModuleException::class)
        ->and($caught->getMessage())->toContain($appDir)
        ->and($caught->getContext())->toContain('Permission denied')
        ->and($caught->getPrevious())->toBeInstanceOf(StreamException::class)
        ->and($errors)->toBeEmpty();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can list any directory');

it(
    'throws when an app module has invalid JSON in composer.json and names the file and the JSON error in the message',
    function (): void {
        $appDir = sys_get_temp_dir() . '/marko-discovery-badjson-' . bin2hex(random_bytes(8));
        mkdir($appDir . '/blog', 0755, true);
        file_put_contents($appDir . '/blog/composer.json', '{"autoload": {"psr-4": {"App\Blog\": "src/"}}}');

        $caught = discoverInAppException($appDir);

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toContain($appDir . '/blog/composer.json')
            ->and($caught->getMessage())->toContain('Syntax error')
            ->and($caught->getSuggestion())->toContain('backslash');
    },
);

it('throws when an app module\'s composer.json is valid JSON but not an object', function (string $contents): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-notobject-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/blog', 0755, true);
    file_put_contents($appDir . '/blog/composer.json', $contents);

    $caught = discoverInAppException($appDir);

    expect($caught)->toBeInstanceOf(ModuleException::class)
        ->and($caught->getMessage())->toContain($appDir . '/blog/composer.json')
        ->and($caught->getMessage())->toContain('JSON object')
        ->and($caught->getMessage())->not->toContain('No error');
})->with([
    'a string' => '"text"',
    'null' => 'null',
    'a list' => '["acme/blog"]',
    'an empty list' => '[]',
]);

it(
    'reports a composer.json list in an app folder that has a module.php as invalid JSON, not as an unregistered folder',
    function (): void {
        $appDir = sys_get_temp_dir() . '/marko-discovery-listphp-' . bin2hex(random_bytes(8));
        mkdir($appDir . '/blog', 0755, true);
        file_put_contents($appDir . '/blog/composer.json', '["acme/blog"]');
        file_put_contents($appDir . '/blog/module.php', "<?php\n\nreturn [];\n");

        $caught = discoverInAppException($appDir);

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toContain($appDir . '/blog/composer.json')
            ->and($caught->getMessage())->toContain('JSON object')
            ->and($caught->getMessage())->not->toContain('not registered as a module');
    },
);

it('throws when a composer.json in the modules directory holds a JSON list', function (): void {
    $modulesDir = sys_get_temp_dir() . '/marko-discovery-modlist-' . bin2hex(random_bytes(8));
    mkdir($modulesDir . '/acme/blog', 0755, true);
    file_put_contents($modulesDir . '/acme/blog/composer.json', '["acme/blog"]');

    try {
        (new ModuleDiscovery(new ManifestParser()))->discoverInModules($modulesDir);
        $caught = null;
    } catch (ModuleException $e) {
        $caught = $e;
    } finally {
        cleanupDirectory($modulesDir);
    }

    expect($caught)->toBeInstanceOf(ModuleException::class)
        ->and($caught->getMessage())->toContain($modulesDir . '/acme/blog/composer.json')
        ->and($caught->getMessage())->toContain('JSON object');
});

it('does not report a composer.json that holds an empty JSON object', function (string $contents): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-emptyobject-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/blog', 0755, true);
    file_put_contents($appDir . '/blog/composer.json', $contents);

    try {
        $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInApp($appDir);
    } finally {
        cleanupDirectory($appDir);
    }

    expect($modules)->toBeEmpty();
})->with([
    'an empty object' => '{}',
    'an empty object after whitespace' => " \n{}",
    'an object with a numeric key' => '{"0": "x"}',
]);

it('skips a vendor package whose composer.json holds a JSON list', function (): void {
    $vendorDir = sys_get_temp_dir() . '/marko-discovery-vendorlist-' . bin2hex(random_bytes(8));
    createTestModule($vendorDir . '/acme/blog', 'acme/blog');
    mkdir($vendorDir . '/acme/broken', 0755, true);
    file_put_contents($vendorDir . '/acme/broken/composer.json', '["acme/broken"]');

    try {
        $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInVendor($vendorDir);
    } finally {
        cleanupDirectory($vendorDir);
    }

    expect($modules)->toHaveCount(1)
        ->and($modules[0]->name)->toBe('acme/blog');
});

it(
    'skips a composer.json list in a vendor or node_modules folder nested in the modules directory',
    function (string $nested): void {
        $modulesDir = sys_get_temp_dir() . '/marko-discovery-nestedlist-' . bin2hex(random_bytes(8));
        createTestModule($modulesDir . '/acme/blog', 'acme/blog');
        mkdir($modulesDir . '/acme/blog-assets/' . $nested . '/pkg/fixtures', 0755, true);
        file_put_contents(
            $modulesDir . '/acme/blog-assets/' . $nested . '/pkg/fixtures/composer.json',
            '["acme/fixtures"]',
        );

        try {
            $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInModules($modulesDir);
        } finally {
            cleanupDirectory($modulesDir);
        }

        expect($modules)->toHaveCount(1)
            ->and($modules[0]->name)->toBe('acme/blog');
    },
)->with(['vendor', 'node_modules']);

it('throws when a module in the modules directory has invalid JSON in composer.json', function (): void {
    $modulesDir = sys_get_temp_dir() . '/marko-discovery-modbad-' . bin2hex(random_bytes(8));
    mkdir($modulesDir . '/acme/blog', 0755, true);
    file_put_contents($modulesDir . '/acme/blog/composer.json', '{"name": "acme/blog",}');

    try {
        (new ModuleDiscovery(new ManifestParser()))->discoverInModules($modulesDir);
        $caught = null;
    } catch (ModuleException $e) {
        $caught = $e;
    } finally {
        cleanupDirectory($modulesDir);
    }

    expect($caught)->toBeInstanceOf(ModuleException::class)
        ->and($caught->getMessage())->toContain($modulesDir . '/acme/blog/composer.json')
        ->and($caught->getMessage())->toContain('Syntax error');
});

it(
    'skips invalid JSON in a vendor or node_modules folder nested in the modules directory',
    function (string $nested): void {
        $modulesDir = sys_get_temp_dir() . '/marko-discovery-nested-' . bin2hex(random_bytes(8));
        createTestModule($modulesDir . '/acme/blog', 'acme/blog');
        mkdir($modulesDir . '/acme/blog-assets/' . $nested . '/pkg/fixtures', 0755, true);
        file_put_contents($modulesDir . '/acme/blog-assets/' . $nested . '/pkg/fixtures/composer.json', '{broken');

        try {
            $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInModules($modulesDir);
        } finally {
            cleanupDirectory($modulesDir);
        }

        expect($modules)->toHaveCount(1)
            ->and($modules[0]->name)->toBe('acme/blog');
    },
)->with(['vendor', 'node_modules']);

it('skips a vendor package with invalid JSON in composer.json', function (): void {
    $vendorDir = sys_get_temp_dir() . '/marko-discovery-vendorbad-' . bin2hex(random_bytes(8));
    createTestModule($vendorDir . '/acme/blog', 'acme/blog');
    mkdir($vendorDir . '/acme/broken', 0755, true);
    file_put_contents($vendorDir . '/acme/broken/composer.json', '{broken');

    try {
        $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInVendor($vendorDir);
    } finally {
        cleanupDirectory($vendorDir);
    }

    expect($modules)->toHaveCount(1)
        ->and($modules[0]->name)->toBe('acme/blog');
});

it('throws when an app folder has a src directory but no composer.json', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-nocomposer-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/blog/src', 0755, true);

    $caught = discoverInAppException($appDir);

    expect($caught)->toBeInstanceOf(ModuleException::class)
        ->and($caught->getMessage())->toContain($appDir . '/blog')
        ->and($caught->getMessage())->toContain('not registered as a module')
        ->and($caught->getMessage())->toContain('"marko": {"module": true}');
});

it('throws when an app folder has a module.php but no composer.json', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-nocomposer-php-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/blog', 0755, true);
    file_put_contents($appDir . '/blog/module.php', "<?php\n\nreturn [];\n");

    $caught = discoverInAppException($appDir);

    expect($caught)->toBeInstanceOf(ModuleException::class)
        ->and($caught->getMessage())->toContain($appDir . '/blog')
        ->and($caught->getMessage())->toContain('not registered as a module');
});

it(
    'throws when an app folder has a src directory and a composer.json without the marko module flag',
    function (): void {
        $appDir = sys_get_temp_dir() . '/marko-discovery-noflag-' . bin2hex(random_bytes(8));
        mkdir($appDir . '/blog/src', 0755, true);
        file_put_contents($appDir . '/blog/composer.json', '{"name": "app/blog", "extra": {"branch-alias": {}}}');

        $caught = discoverInAppException($appDir);

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toContain($appDir . '/blog')
            ->and($caught->getMessage())->toContain('not registered as a module');
    },
);

it(
    'throws when an app folder sets the marko module flag to a value that is not a boolean',
    function (string $flag): void {
        $appDir = sys_get_temp_dir() . '/marko-discovery-badflag-' . bin2hex(random_bytes(8));
        mkdir($appDir . '/blog/src', 0755, true);
        file_put_contents(
            $appDir . '/blog/composer.json',
            '{"name": "app/blog", "extra": {"marko": {"module": ' . $flag . '}}}',
        );

        $caught = discoverInAppException($appDir);

        expect($caught)->toBeInstanceOf(ModuleException::class)
            ->and($caught->getMessage())->toContain($appDir . '/blog')
            ->and($caught->getMessage())->toContain('not registered as a module');
    },
)->with(['a string' => '"true"', 'null' => 'null']);

it('suggests the flag to add and how to opt out for an unregistered app folder', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-suggest-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/blog/src', 0755, true);

    $caught = discoverInAppException($appDir);

    expect($caught)->toBeInstanceOf(ModuleException::class)
        ->and($caught->getSuggestion())->toContain('"extra": {"marko": {"module": true}}')
        ->and($caught->getSuggestion())->toContain('move the folder out of app/')
        ->and($caught->getSuggestion())->toContain('"extra": {"marko": {"module": false}}');
});

it('skips an app folder that has a package.json but no composer.json or module.php', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-js-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/frontend/src', 0755, true);
    file_put_contents($appDir . '/frontend/package.json', '{"name": "frontend"}');

    try {
        $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInApp($appDir);
    } finally {
        cleanupDirectory($appDir);
    }

    expect($modules)->toBeEmpty();
});

it('skips an app folder whose composer.json sets the marko module flag to false', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-optout-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/tools/src', 0755, true);
    file_put_contents(
        $appDir . '/tools/composer.json',
        '{"name": "app/tools", "extra": {"marko": {"module": false}}}',
    );

    try {
        $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInApp($appDir);
    } finally {
        cleanupDirectory($appDir);
    }

    expect($modules)->toBeEmpty();
});

it('skips an app folder that has neither a src directory nor a module.php', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-plain-' . bin2hex(random_bytes(8));
    mkdir($appDir . '/notes', 0755, true);
    file_put_contents($appDir . '/notes/composer.json', '{"name": "app/notes"}');
    mkdir($appDir . '/empty', 0755, true);

    try {
        $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInApp($appDir);
    } finally {
        cleanupDirectory($appDir);
    }

    expect($modules)->toBeEmpty();
});

it('keeps the plugin keys of module.php on a discovered module', function (): void {
    $appDir = sys_get_temp_dir() . '/marko-discovery-plugins-' . bin2hex(random_bytes(8));
    $keys = [
        'plugins' => ['Acme\\Service' => ['place' => ['before' => ['Acme\\FirstPlugin']]]],
        'disabledPlugins' => ['Acme\\OffPlugin'],
        'enabledPlugins' => ['Acme\\OnPlugin'],
    ];
    createTestModule($appDir . '/store', 'app/store', modulePhp: $keys);

    try {
        $modules = (new ModuleDiscovery(new ManifestParser()))->discoverInApp($appDir);
    } finally {
        cleanupDirectory($appDir);
    }

    expect($modules[0]->plugins)->toBe($keys['plugins'])
        ->and($modules[0]->disabledPlugins)->toBe($keys['disabledPlugins'])
        ->and($modules[0]->enabledPlugins)->toBe($keys['enabledPlugins']);
});
