<?php

declare(strict_types=1);

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoveryScope;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Discovery\ParsedFiles;
use Marko\Core\Discovery\VendorAttributeFiles;
use Marko\Core\Exceptions\ModuleException;

/**
 * Write the files into a temporary project, enable the record for its vendor directory, run the
 * callback on the project directory and its unique namespace, then remove it. `__NS__` in a file
 * stands for that namespace.
 *
 * @param array<string, string> $files PHP source without the opening tag, keyed by relative path
 */
function vendorListWithProject(
    array $files,
    Closure $callback,
): void {
    $root = sys_get_temp_dir() . '/marko_vendor_list_' . bin2hex(random_bytes(8));
    $namespace = 'VendorList' . bin2hex(random_bytes(8));
    mkdir("$root/vendor/acme/blog/src", 0755, true);

    foreach ($files as $path => $code) {
        if (!is_dir(dirname("$root/$path"))) {
            mkdir(dirname("$root/$path"), 0755, true);
        }

        file_put_contents("$root/$path", str_replace('__NS__', $namespace, "<?php\n\n$code\n"));
    }

    VendorAttributeFiles::enable("$root/vendor");

    try {
        $callback($root, $namespace);
    } finally {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }

        rmdir($root);
    }
}

/**
 * The paths findPhpFilesWithAttributes() yields.
 *
 * @return list<string>
 */
function vendorListPaths(
    string $directory,
): array {
    return array_map(
        fn (SplFileInfo $file): string => $file->getPathname(),
        iterator_to_array(new ClassFileParser()->findPhpFilesWithAttributes($directory), false),
    );
}

function vendorListResetState(): void
{
    VendorAttributeFiles::clear();
    DiscoverySkips::clear();
    DiscoveryScope::close();
    ParsedFiles::clear();
}

beforeEach(function (): void {
    vendorListResetState();
});

afterEach(function (): void {
    vendorListResetState();
});

it('serves the recorded files that still exist without a walk or a read', function (): void {
    vendorListWithProject(
        [
            'vendor/acme/blog/src/First.php' => '',
            'vendor/acme/blog/src/Second.php' => '',
            'vendor/acme/blog/src/Unlisted.php' => '',
        ],
        function (string $root): void {
            $directory = "$root/vendor/acme/blog/src";
            VendorAttributeFiles::record(
                $directory,
                ["$directory/Second.php", "$directory/Gone.php", "$directory/First.php"],
            );
            DiscoveryScope::open();
            $walks = DiscoveryScope::walkCount();
            $reads = DiscoveryScope::readCount();

            $paths = vendorListPaths($directory);

            expect($paths)->toBe(["$directory/Second.php", "$directory/First.php"])
                ->and(DiscoveryScope::walkCount() - $walks)->toBe(0)
                ->and(DiscoveryScope::readCount() - $reads)->toBe(0);
        },
    );
});

it('lists every PHP file of a directory the record does not cover', function (): void {
    vendorListWithProject(
        ['app/blog/src/First.php' => '', 'app/blog/src/Second.php' => ''],
        function (string $root): void {
            $directory = "$root/app/blog/src";
            // A list for a directory outside vendor must not be served
            VendorAttributeFiles::record($directory, ["$directory/First.php"]);

            $paths = vendorListPaths($directory);
            sort($paths);

            expect($paths)->toBe(["$directory/First.php", "$directory/Second.php"]);
        },
    );
});

it('lists a vendor file that carries an attribute', function (
    string $candidate,
    ?string $inherited,
    bool $loaded,
): void {
    $files = ['vendor/acme/blog/src/Candidate.php' => "namespace __NS__;\n\n$candidate"];

    // Outside src, so it is not part of the list
    if ($inherited !== null) {
        $files['vendor/acme/blog/support/Inherited.php'] = "namespace __NS__;\n\n$inherited";
    }

    vendorListWithProject($files, function (string $root, string $namespace) use ($inherited, $loaded): void {
        if ($inherited !== null) {
            require_once "$root/vendor/acme/blog/support/Inherited.php";
        }

        $directory = "$root/vendor/acme/blog/src";

        $paths = vendorListPaths($directory);

        expect($paths)->toBe(["$directory/Candidate.php"])
            ->and(VendorAttributeFiles::find($directory))->toBe(["$directory/Candidate.php"])
            ->and(class_exists("$namespace\\Candidate", false))->toBe($loaded);
    });
})->with([
    'on the class' => ["#[\\Acme\\Tags\\Tag]\nclass Candidate {}", null, false],
    'on a method inherited from a parent' => [
        'class Candidate extends Inherited {}',
        'class Inherited { #[\\Acme\\Tags\\Tag] public function handle(): void {} }',
        true,
    ],
    'on a method of a trait' => [
        'class Candidate { use Inherited; }',
        'trait Inherited { #[\\Acme\\Tags\\Tag] public function handle(): void {} }',
        true,
    ],
    'on an inherited property' => [
        'class Candidate extends Inherited {}',
        'class Inherited { #[\\Acme\\Tags\\Tag] public string $title; }',
        true,
    ],
    'on an inherited class constant' => [
        'class Candidate extends Inherited {}',
        'class Inherited { #[\\Acme\\Tags\\Tag] public const string NAME = "name"; }',
        true,
    ],
]);

it('leaves out a vendor file that cannot carry an attribute', function (string $code): void {
    vendorListWithProject(
        ['vendor/acme/blog/src/Candidate.php' => "namespace __NS__;\n\n$code"],
        function (string $root, string $namespace): void {
            $directory = "$root/vendor/acme/blog/src";

            $paths = vendorListPaths($directory);

            // A file without a class is not loaded, so its function is never declared
            expect($paths)->toBeEmpty()
                ->and(VendorAttributeFiles::find($directory))->toBeArray()->toBeEmpty()
                ->and(function_exists("$namespace\\candidate_helper"))->toBeFalse();
        },
    );
})->with([
    'a plain class' => 'class Candidate { public string $title; public const string NAME = "name"; '
        . 'public function handle(): void {} }',
    'an interface' => 'interface Candidate { public function handle(): void; }',
    'a trait' => 'trait Candidate { public function handle(): void {} }',
    'an enum' => 'enum Candidate { case First; public function handle(): void {} }',
    'a file without a class' => 'function candidate_helper(): void {}',
]);

it('lists a vendor file without an attribute that is skipped for a suggested package', function (): void {
    vendorListWithProject(
        ['vendor/acme/blog/src/Candidate.php' => "namespace __NS__;\n\nclass Candidate extends \\Marko\\Nope\\Foo {}"],
        function (string $root, string $namespace): void {
            file_put_contents(
                "$root/vendor/acme/blog/composer.json",
                '{"name": "acme/blog", "suggest": {"marko/nope": "Adds the nope feature"}}',
            );
            $directory = "$root/vendor/acme/blog/src";
            // Another parser tried the file first: require_once does not run it again for the build
            new ClassFileParser()->loadClass("$directory/Candidate.php", "$namespace\\Candidate");

            $paths = vendorListPaths($directory);

            expect($paths)->toBe(["$directory/Candidate.php"])
                ->and(VendorAttributeFiles::find($directory))->toBe(["$directory/Candidate.php"]);
        },
    );
});

it('throws the error of loadClass and records no list when a vendor file cannot be loaded', function (
    string $missingClass,
    string $exception,
): void {
    vendorListWithProject(
        ['vendor/acme/blog/src/Candidate.php' => "namespace __NS__;\n\nclass Candidate extends \\$missingClass {}"],
        function (string $root) use ($exception): void {
            $directory = "$root/vendor/acme/blog/src";

            expect(fn (): array => vendorListPaths($directory))->toThrow($exception)
                ->and(VendorAttributeFiles::find($directory))->toBeNull()
                // The next ask builds anew and does not serve a partial list
                ->and(VendorAttributeFiles::all())->toBeEmpty();
        },
    );
})->with([
    'a missing Marko class' => ['Marko\\Nope\\Foo', ModuleException::class],
    'a missing class of another vendor' => ['Vendor\\Missing\\Base', Error::class],
]);

it('builds the list of a directory once', function (): void {
    vendorListWithProject(
        ['vendor/acme/blog/src/First.php' => "namespace __NS__;\n\n#[\\Acme\\Tags\\Tag]\nclass First {}"],
        function (string $root): void {
            $directory = "$root/vendor/acme/blog/src";
            vendorListPaths($directory);
            // A second build would find this file
            file_put_contents("$directory/Added.php", "<?php\n\n#[\\Acme\\Tags\\Tag]\nclass Added {}\n");
            // Counted without an open scope too, so its caches cannot hide a rebuild
            $walks = DiscoveryScope::walkCount();
            $reads = DiscoveryScope::readCount();

            $paths = vendorListPaths($directory);

            expect($paths)->toBe(["$directory/First.php"])
                ->and(DiscoveryScope::walkCount() - $walks)->toBe(0)
                ->and(DiscoveryScope::readCount() - $reads)->toBe(0);
        },
    );
});
