<?php

declare(strict_types=1);

use Marko\Core\Discovery\ClassFileParser;
use Marko\Database\Seed\SeederDefinition;
use Marko\Database\Seed\SeederDiscovery;

function createSeederFile(
    string $path,
    string $namespace,
    string $className,
    string $seederName,
    int $order = 0,
): void {
    $orderParam = $order !== 0 ? ", order: $order" : '';
    $seederCode = <<<PHP
<?php

declare(strict_types=1);

namespace $namespace;

use Marko\Database\Seed\Seeder;
use Marko\Database\Seed\SeederInterface;

#[Seeder(name: '$seederName'$orderParam)]
class $className implements SeederInterface
{
    public function run(): void
    {
        // Seed data
    }
}
PHP;
    file_put_contents($path, $seederCode);
}

function cleanupDir(
    string $dir,
): void {
    if (!is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($iterator as $file) {
        if ($file->isDir()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }

    rmdir($dir);
}

describe('SeederDiscovery', function (): void {
    it('discovers seeders via #[Seeder] attribute', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir . '/Seed', 0755, true);

        $seederCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace TestSeederModule;

use Marko\Database\Seed\Seeder;
use Marko\Database\Seed\SeederInterface;

#[Seeder(name: 'users')]
class UserSeeder implements SeederInterface
{
    public function run(): void
    {
        // Seed users
    }
}
PHP;
        file_put_contents($tempDir . '/Seed/UserSeeder.php', $seederCode);

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $seeders = $discovery->discoverInPath($tempDir . '/Seed');

            expect($seeders)->toHaveCount(1)
                ->and($seeders[0])->toBeInstanceOf(SeederDefinition::class)
                ->and($seeders[0]->seederClass)->toBe('TestSeederModule\\UserSeeder')
                ->and($seeders[0]->name)->toBe('users')
                ->and($seeders[0]->order)->toBe(0);
        } finally {
            unlink($tempDir . '/Seed/UserSeeder.php');
            rmdir($tempDir . '/Seed');
            rmdir($tempDir);
        }
    });

    it('ignores classes without #[Seeder] attribute', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir . '/Seed', 0755, true);

        $classCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace TestSeederModule2;

class NotASeeder
{
    public function doSomething(): void {}
}
PHP;
        file_put_contents($tempDir . '/Seed/NotASeeder.php', $classCode);

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $seeders = $discovery->discoverInPath($tempDir . '/Seed');

            expect($seeders)->toBeEmpty();
        } finally {
            unlink($tempDir . '/Seed/NotASeeder.php');
            rmdir($tempDir . '/Seed');
            rmdir($tempDir);
        }
    });

    it('extracts order from attribute', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir . '/Seed', 0755, true);

        $seederCode = <<<'PHP'
<?php

declare(strict_types=1);

namespace TestSeederModule3;

use Marko\Database\Seed\Seeder;
use Marko\Database\Seed\SeederInterface;

#[Seeder(name: 'posts', order: 10)]
class PostSeeder implements SeederInterface
{
    public function run(): void
    {
        // Seed posts
    }
}
PHP;
        file_put_contents($tempDir . '/Seed/PostSeeder.php', $seederCode);

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $seeders = $discovery->discoverInPath($tempDir . '/Seed');

            expect($seeders)->toHaveCount(1)
                ->and($seeders[0]->name)->toBe('posts')
                ->and($seeders[0]->order)->toBe(10);
        } finally {
            unlink($tempDir . '/Seed/PostSeeder.php');
            rmdir($tempDir . '/Seed');
            rmdir($tempDir);
        }
    });

    it('discovers seeders in vendor/*/*/Seed/', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        $vendorPath = $tempDir . '/vendor/acme/blog/Seed';
        mkdir($vendorPath, 0755, true);

        createSeederFile(
            $vendorPath . '/VendorSeeder.php',
            'VendorAcmeBlog' . bin2hex(random_bytes(8)),
            'VendorSeeder',
            'vendor-seeder',
        );

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $seeders = $discovery->discoverInVendor($tempDir . '/vendor');

            expect($seeders)->toHaveCount(1)
                ->and($seeders[0]->name)->toBe('vendor-seeder');
        } finally {
            cleanupDir($tempDir);
        }
    });

    it('discovers seeders in modules/*/*/Seed/', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        $modulesPath = $tempDir . '/modules/acme/blog/Seed';
        mkdir($modulesPath, 0755, true);

        createSeederFile(
            $modulesPath . '/ModuleSeeder.php',
            'ModulesAcmeBlog' . bin2hex(random_bytes(8)),
            'ModuleSeeder',
            'module-seeder',
        );

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $seeders = $discovery->discoverInModules($tempDir . '/modules');

            expect($seeders)->toHaveCount(1)
                ->and($seeders[0]->name)->toBe('module-seeder');
        } finally {
            cleanupDir($tempDir);
        }
    });

    it('discovers seeders in app/*/Seed/', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        $appPath = $tempDir . '/app/blog/Seed';
        mkdir($appPath, 0755, true);

        createSeederFile(
            $appPath . '/AppSeeder.php',
            'AppBlog' . bin2hex(random_bytes(8)),
            'AppSeeder',
            'app-seeder',
        );

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $seeders = $discovery->discoverInApp($tempDir . '/app');

            expect($seeders)->toHaveCount(1)
                ->and($seeders[0]->name)->toBe('app-seeder');
        } finally {
            cleanupDir($tempDir);
        }
    });

    it('discovers seeders in src/Seed of an app module', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        $seedPath = $tempDir . '/app/blog/src/Seed';
        mkdir($seedPath, 0755, true);

        createSeederFile(
            $seedPath . '/SrcAppSeeder.php',
            'SrcAppBlog' . bin2hex(random_bytes(8)),
            'SrcAppSeeder',
            'src-app-seeder',
        );

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $seeders = $discovery->discoverInApp($tempDir . '/app');

            expect($seeders)->toHaveCount(1)
                ->and($seeders[0]->name)->toBe('src-app-seeder');
        } finally {
            cleanupDir($tempDir);
        }
    });

    it('discovers seeders in src/Seed of a modules and a vendor package', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir . '/vendor/acme/blog/src/Seed', 0755, true);
        mkdir($tempDir . '/modules/acme/blog/src/Seed', 0755, true);

        createSeederFile(
            $tempDir . '/vendor/acme/blog/src/Seed/SrcVendorSeeder.php',
            'SrcVendorAcmeBlog' . bin2hex(random_bytes(8)),
            'SrcVendorSeeder',
            'src-vendor-seeder',
        );
        createSeederFile(
            $tempDir . '/modules/acme/blog/src/Seed/SrcModuleSeeder.php',
            'SrcModulesAcmeBlog' . bin2hex(random_bytes(8)),
            'SrcModuleSeeder',
            'src-module-seeder',
        );

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $vendorSeeders = $discovery->discoverInVendor($tempDir . '/vendor');
            $moduleSeeders = $discovery->discoverInModules($tempDir . '/modules');

            expect($vendorSeeders)->toHaveCount(1)
                ->and($vendorSeeders[0]->name)->toBe('src-vendor-seeder')
                ->and($moduleSeeders)->toHaveCount(1)
                ->and($moduleSeeders[0]->name)->toBe('src-module-seeder');
        } finally {
            cleanupDir($tempDir);
        }
    });

    it('keeps the module order and lists Seed before src/Seed', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir . '/app/a/Seed', 0755, true);
        mkdir($tempDir . '/app/a/src/Seed', 0755, true);
        mkdir($tempDir . '/app/a-b/Seed', 0755, true);

        createSeederFile(
            $tempDir . '/app/a/Seed/OrderSeeder.php',
            'OrderA' . bin2hex(random_bytes(8)),
            'OrderSeeder',
            'a-seed',
        );
        createSeederFile(
            $tempDir . '/app/a/src/Seed/OrderSeeder.php',
            'OrderASrc' . bin2hex(random_bytes(8)),
            'OrderSeeder',
            'a-src-seed',
        );
        createSeederFile(
            $tempDir . '/app/a-b/Seed/OrderSeeder.php',
            'OrderAB' . bin2hex(random_bytes(8)),
            'OrderSeeder',
            'a-b-seed',
        );

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $names = array_map(
                fn (SeederDefinition $seeder): string => $seeder->name,
                $discovery->discoverInApp($tempDir . '/app'),
            );

            expect($names)->toBe(['a-b-seed', 'a-seed', 'a-src-seed']);
        } finally {
            cleanupDir($tempDir);
        }
    });

    it('still discovers seeders in Seed next to src', function (): void {
        $tempDir = sys_get_temp_dir() . '/marko_test_' . bin2hex(random_bytes(8));
        mkdir($tempDir . '/app/blog/Seed', 0755, true);
        mkdir($tempDir . '/app/blog/src', 0755, true);

        createSeederFile(
            $tempDir . '/app/blog/Seed/NextToSrcSeeder.php',
            'NextToSrc' . bin2hex(random_bytes(8)),
            'NextToSrcSeeder',
            'next-to-src-seeder',
        );

        try {
            $discovery = new SeederDiscovery(new ClassFileParser());
            $seeders = $discovery->discoverInApp($tempDir . '/app');

            expect($seeders)->toHaveCount(1)
                ->and($seeders[0]->name)->toBe('next-to-src-seeder');
        } finally {
            cleanupDir($tempDir);
        }
    });
});
