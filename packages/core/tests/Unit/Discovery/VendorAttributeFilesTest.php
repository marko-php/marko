<?php

declare(strict_types=1);

use Marko\Core\Discovery\VendorAttributeFiles;

/**
 * Create the directories and the symlinks (link => target) in a temporary directory, run the
 * callback on it, then remove it. All paths are relative to that directory.
 *
 * @param list<string> $directories
 * @param array<string, string> $links
 */
function vendorAttributeFilesWithTree(
    array $directories,
    array $links,
    callable $callback,
): void {
    $tempDir = sys_get_temp_dir() . '/marko_vendor_files_' . bin2hex(random_bytes(8));
    mkdir($tempDir, 0755, true);

    foreach ($directories as $directory) {
        mkdir("$tempDir/$directory", 0755, true);
    }

    foreach ($links as $link => $target) {
        if (!is_dir(dirname("$tempDir/$link"))) {
            mkdir(dirname("$tempDir/$link"), 0755, true);
        }

        symlink("$tempDir/$target", "$tempDir/$link");
    }

    try {
        $callback($tempDir);
    } finally {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            // isDir() is true for a link to a directory, which only unlink() removes
            if (
                $entry->isDir()
                && !$entry->isLink()
            ) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }

        rmdir($tempDir);
    }
}

beforeEach(function (): void {
    VendorAttributeFiles::clear();
});

afterEach(function (): void {
    VendorAttributeFiles::clear();
});

it('covers a directory inside vendor when enabled', function (): void {
    vendorAttributeFilesWithTree(['vendor/acme/blog/src'], [], function (string $dir): void {
        VendorAttributeFiles::enable("$dir/vendor");

        expect(VendorAttributeFiles::isEnabled())->toBeTrue()
            ->and(VendorAttributeFiles::covers("$dir/vendor/acme/blog/src"))->toBeTrue();
    });
});

it('does not cover a directory when not enabled', function (): void {
    vendorAttributeFilesWithTree(['vendor/acme/blog/src'], [], function (string $dir): void {
        expect(VendorAttributeFiles::isEnabled())->toBeFalse()
            ->and(VendorAttributeFiles::covers("$dir/vendor/acme/blog/src"))->toBeFalse();
    });
});

it('does not cover a vendor directory that is a symlink to a path outside vendor', function (): void {
    // The target's name starts with "vendor", so only a whole path segment may match
    vendorAttributeFilesWithTree(
        ['vendor-x/blog/src'],
        ['vendor/acme/blog' => 'vendor-x/blog'],
        function (string $dir): void {
            VendorAttributeFiles::enable("$dir/vendor");

            expect(is_dir("$dir/vendor/acme/blog/src"))->toBeTrue()
                ->and(VendorAttributeFiles::covers("$dir/vendor/acme/blog/src"))->toBeFalse();
        },
    );
});

it('does not cover a directory outside vendor', function (string $directory): void {
    vendorAttributeFilesWithTree(
        ['app/blog', 'vendor-x/pkg', 'vendor/acme/blog'],
        ['modules/linked' => 'vendor/acme/blog'],
        function (string $dir) use ($directory): void {
            VendorAttributeFiles::enable("$dir/vendor");

            expect(VendorAttributeFiles::covers("$dir/$directory"))->toBeFalse();
        },
    );
})->with([
    'an app directory' => 'app/blog',
    'a sibling named vendor-x' => 'vendor-x/pkg',
    'a modules symlink that points into vendor' => 'modules/linked',
    'a directory that does not exist' => 'vendor/acme/missing',
]);

it('returns the recorded files of a directory in the order they were recorded', function (): void {
    $blog = ['/vendor/acme/blog/src/Zeta.php', '/vendor/acme/blog/src/Alpha.php'];

    VendorAttributeFiles::record('/vendor/acme/blog/src', $blog);
    VendorAttributeFiles::record('/vendor/acme/empty/src', []);

    expect(VendorAttributeFiles::find('/vendor/acme/blog/src'))->toBe($blog)
        ->and(VendorAttributeFiles::find('/vendor/acme/empty/src'))->toBeArray()->toBeEmpty()
        ->and(VendorAttributeFiles::find('/vendor/acme/shop/src'))->toBeNull()
        ->and(VendorAttributeFiles::all())->toBe([
            '/vendor/acme/blog/src' => $blog,
            '/vendor/acme/empty/src' => [],
        ]);
});

it('holds no lists and covers nothing after clear', function (): void {
    vendorAttributeFilesWithTree(['vendor/acme/blog/src'], [], function (string $dir): void {
        $directory = "$dir/vendor/acme/blog/src";
        VendorAttributeFiles::enable("$dir/vendor");
        VendorAttributeFiles::record($directory, ["$directory/Post.php"]);

        VendorAttributeFiles::clear();

        expect(VendorAttributeFiles::isEnabled())->toBeFalse()
            ->and(VendorAttributeFiles::covers($directory))->toBeFalse()
            ->and(VendorAttributeFiles::find($directory))->toBeNull()
            ->and(VendorAttributeFiles::all())->toBeEmpty();
    });
});
