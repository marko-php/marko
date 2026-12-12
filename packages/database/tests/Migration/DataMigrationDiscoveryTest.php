<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Database\Exceptions\MigrationException;
use Marko\Database\Migration\DataMigrationDiscovery;
use Marko\Database\Tests\Migration\Helpers;

/**
 * Create a Marko module folder holding one file, which is a data migration unless a source is given.
 */
function dataMigrationModule(
    string $module,
    string $file,
    string $source = '<?php return new class {};',
): void {
    if (!is_dir("$module/" . dirname($file))) {
        mkdir("$module/" . dirname($file), 0777, true);
    }

    file_put_contents("$module/composer.json", json_encode([
        'name' => 'acme/module',
        'extra' => ['marko' => ['module' => true]],
    ], JSON_THROW_ON_ERROR));
    file_put_contents("$module/$file", $source);
}

describe('DataMigrationDiscovery', function (): void {
    beforeEach(function (): void {
        $this->tempDir = sys_get_temp_dir() . '/marko_data_migration_test_' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0777, true);
    });

    afterEach(function (): void {
        Helpers::removeDirectory($this->tempDir);
    });

    it('discovers data migrations in vendor/*/*/Data/', function (): void {
        // Create vendor structure
        $vendorPath = $this->tempDir . '/vendor/acme/blog/Data';
        mkdir($vendorPath, 0777, true);

        file_put_contents($vendorPath . '/001_insert_statuses.php', '<?php return new class {};');
        file_put_contents($vendorPath . '/002_insert_categories.php', '<?php return new class {};');

        $paths = new ProjectPaths($this->tempDir);
        $discovery = new DataMigrationDiscovery($paths);

        $migrations = $discovery->discover();

        expect($migrations)
            ->toHaveCount(2)
            ->and(array_column($migrations, 'name'))->toBe([
                '001_insert_statuses',
                '002_insert_categories',
            ]);
    });

    it('discovers data migrations in modules/*/*/Data/', function (): void {
        // Create modules structure
        $modulesPath = $this->tempDir . '/modules/acme/cms/Data';
        mkdir($modulesPath, 0777, true);

        file_put_contents($modulesPath . '/001_insert_pages.php', '<?php return new class {};');

        $paths = new ProjectPaths($this->tempDir);
        $discovery = new DataMigrationDiscovery($paths);

        $migrations = $discovery->discover();

        expect($migrations)
            ->toHaveCount(1)
            ->and($migrations[0]['name'])->toBe('001_insert_pages')
            ->and($migrations[0]['source'])->toBe('modules');
    });

    it('discovers data migrations in app/*/Data/', function (): void {
        // Create app structure
        $appPath = $this->tempDir . '/app/blog/Data';
        mkdir($appPath, 0777, true);

        file_put_contents($appPath . '/001_insert_custom_statuses.php', '<?php return new class {};');

        $paths = new ProjectPaths($this->tempDir);
        $discovery = new DataMigrationDiscovery($paths);

        $migrations = $discovery->discover();

        expect($migrations)
            ->toHaveCount(1)
            ->and($migrations[0]['name'])->toBe('001_insert_custom_statuses')
            ->and($migrations[0]['source'])->toBe('app');
    });

    it('applies data migrations in filename order', function (): void {
        // Create migrations across multiple sources
        $vendorPath = $this->tempDir . '/vendor/acme/blog/Data';
        $modulesPath = $this->tempDir . '/modules/custom/cms/Data';
        $appPath = $this->tempDir . '/app/blog/Data';

        mkdir($vendorPath, 0777, true);
        mkdir($modulesPath, 0777, true);
        mkdir($appPath, 0777, true);

        // Create in random order
        file_put_contents($appPath . '/003_app_data.php', '<?php return new class {};');
        file_put_contents($vendorPath . '/001_vendor_data.php', '<?php return new class {};');
        file_put_contents($modulesPath . '/002_modules_data.php', '<?php return new class {};');

        $paths = new ProjectPaths($this->tempDir);
        $discovery = new DataMigrationDiscovery($paths);

        $migrations = $discovery->discover();
        $names = array_column($migrations, 'name');

        // Should be sorted by filename across all sources
        expect($names)->toBe([
            '001_vendor_data',
            '002_modules_data',
            '003_app_data',
        ]);
    });

    it('returns empty array when no data migrations exist', function (): void {
        $paths = new ProjectPaths($this->tempDir);
        $discovery = new DataMigrationDiscovery($paths);

        $migrations = $discovery->discover();

        expect($migrations)->toBe([]);
    });

    it('includes full path in discovered migrations', function (): void {
        $vendorPath = $this->tempDir . '/vendor/acme/blog/Data';
        mkdir($vendorPath, 0777, true);

        file_put_contents($vendorPath . '/001_insert_data.php', '<?php return new class {};');

        $paths = new ProjectPaths($this->tempDir);
        $discovery = new DataMigrationDiscovery($paths);

        $migrations = $discovery->discover();

        expect($migrations[0]['path'])->toBe($vendorPath . '/001_insert_data.php');
    });

    it('discovers data migrations in src/Data of app, modules and vendor', function (): void {
        $folders = [
            'vendor/acme/blog' => '001_vendor_data',
            'modules/custom/cms' => '002_modules_data',
            'app/shop' => '003_app_data',
        ];

        foreach ($folders as $package => $name) {
            dataMigrationModule("$this->tempDir/$package", "src/Data/$name.php");
        }

        $migrations = new DataMigrationDiscovery(new ProjectPaths($this->tempDir))->discover();

        expect($migrations)->toBe([
            [
                'name' => '001_vendor_data',
                'path' => "$this->tempDir/vendor/acme/blog/src/Data/001_vendor_data.php",
                'source' => 'vendor',
            ],
            [
                'name' => '002_modules_data',
                'path' => "$this->tempDir/modules/custom/cms/src/Data/002_modules_data.php",
                'source' => 'modules',
            ],
            [
                'name' => '003_app_data',
                'path' => "$this->tempDir/app/shop/src/Data/003_app_data.php",
                'source' => 'app',
            ],
        ]);
    });

    it('does not scan src/Data of a package that is not a Marko module', function (): void {
        $plain = "$this->tempDir/vendor/acme/coverage";
        $bare = "$this->tempDir/vendor/acme/bare";
        dataMigrationModule($plain, 'src/Data/001_hidden.php');
        dataMigrationModule($plain, 'Data/002_shown.php');
        file_put_contents("$plain/composer.json", json_encode(['name' => 'acme/coverage'], JSON_THROW_ON_ERROR));
        mkdir("$bare/src/Data", 0777, true);
        file_put_contents("$bare/src/Data/003_hidden.php", '<?php return new class {};');

        $migrations = new DataMigrationDiscovery(new ProjectPaths($this->tempDir))->discover();

        expect(array_column($migrations, 'name'))->toBe(['002_shown']);
    });

    it('skips a file in src/Data that declares a named class, interface, trait or enum', function (
        string $declaration,
    ): void {
        $module = "$this->tempDir/app/blog";
        dataMigrationModule($module, 'src/Data/001_statuses.php');
        dataMigrationModule(
            $module,
            'src/Data/002_helper.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Blog\\Data;\n\n$declaration\n\n"
            . "throw new RuntimeException('This file must only be read.');\n",
        );

        $migrations = new DataMigrationDiscovery(new ProjectPaths($this->tempDir))->discover();

        expect(array_column($migrations, 'name'))->toBe(['001_statuses']);
    })->with([
        'class' => ['class Helper {}'],
        'interface' => ['interface Helper {}'],
        'trait' => ['trait Helper {}'],
        'enum' => ['enum Helper {}'],
    ]);

    it('still discovers data migrations in Data next to src', function (): void {
        $plain = "$this->tempDir/vendor/acme/plain";
        mkdir("$plain/Data", 0777, true);
        file_put_contents("$plain/Data/001_plain.php", '<?php namespace Acme\\Plain; class Helper {}');
        dataMigrationModule("$this->tempDir/app/blog", 'Data/002_statuses.php');

        $migrations = new DataMigrationDiscovery(new ProjectPaths($this->tempDir))->discover();

        expect(array_column($migrations, 'name'))->toBe(['001_plain', '002_statuses']);
    });

    it('throws when one module has the same data migration name in Data and src/Data', function (): void {
        $module = "$this->tempDir/app/blog";
        dataMigrationModule($module, 'Data/001_statuses.php');
        dataMigrationModule($module, 'src/Data/001_statuses.php');

        $discovery = new DataMigrationDiscovery(new ProjectPaths($this->tempDir));

        try {
            $discovery->discover();
            $exception = null;
        } catch (MigrationException $exception) {
        }

        expect($exception)->toBeInstanceOf(MigrationException::class)
            ->and($exception->getMessage())
            ->toContain('001_statuses')
            ->toContain("$module/Data/001_statuses.php")
            ->toContain("$module/src/Data/001_statuses.php");
    });

    it('does not throw for the same name in two modules or for a named class that shares a name', function (): void {
        dataMigrationModule("$this->tempDir/app/blog", 'src/Data/001_statuses.php');
        dataMigrationModule("$this->tempDir/app/shop", 'Data/001_statuses.php');
        dataMigrationModule("$this->tempDir/app/cms", 'Data/002_pages.php');
        dataMigrationModule("$this->tempDir/app/cms", 'src/Data/002_pages.php', '<?php class Pages {}');

        $migrations = new DataMigrationDiscovery(new ProjectPaths($this->tempDir))->discover();

        expect(array_column($migrations, 'path'))->toBe([
            "$this->tempDir/app/blog/src/Data/001_statuses.php",
            "$this->tempDir/app/shop/Data/001_statuses.php",
            "$this->tempDir/app/cms/Data/002_pages.php",
        ]);
    });

    it('lists the places it searches for data migrations', function (): void {
        $locations = new DataMigrationDiscovery(new ProjectPaths($this->tempDir))->searchedLocations();

        expect($locations)->toBe([
            "$this->tempDir/vendor/*/*/Data",
            "$this->tempDir/vendor/*/*/src/Data (Marko modules only)",
            "$this->tempDir/modules/*/*/Data",
            "$this->tempDir/modules/*/*/src/Data (Marko modules only)",
            "$this->tempDir/app/*/Data",
            "$this->tempDir/app/*/src/Data (Marko modules only)",
        ]);
    });
});
