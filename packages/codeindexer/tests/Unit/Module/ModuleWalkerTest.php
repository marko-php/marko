<?php

declare(strict_types=1);

use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\Core\Path\ProjectPaths;

$fixtures = __DIR__ . '/../../Fixtures/MiniMonorepo';

function walkerWritePackage(
    string $dir,
    string $name,
    bool $flagged,
    ?string $manifestCode = null,
): void {
    mkdir($dir, 0777, true);

    $composer = ['name' => $name];
    if ($flagged) {
        $composer['extra'] = ['marko' => ['module' => true]];
    }

    file_put_contents($dir . '/composer.json', json_encode($composer));

    if ($manifestCode !== null) {
        file_put_contents($dir . '/module.php', "<?php\n\n" . $manifestCode . "\n");
    }
}

function walkerMarkerManifest(): string
{
    return "file_put_contents(__DIR__ . '/executed.marker', 'x');\nreturn [];";
}

function walkerRemoveTree(
    string $dir,
): void {
    foreach (scandir($dir) ?: [] as $item) {
        if (
            $item === '.'
            || $item === '..'
        ) {
            continue;
        }

        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            walkerRemoveTree($path);
        } else {
            unlink($path);
        }
    }

    rmdir($dir);
}

it('discovers vendor modules two levels deep', function () use ($fixtures): void {
    $walker = new ModuleWalker(new ProjectPaths($fixtures));

    $results = $walker->walk();
    $names = array_map(fn (ModuleInfo $m): string => $m->name, $results);

    expect(in_array('foo/bar', $names, true))->toBeTrue()
        ->and(in_array('foo/baz', $names, true))->toBeTrue();
});

it('still indexes app modules one level deep', function () use ($fixtures): void {
    $walker = new ModuleWalker(new ProjectPaths($fixtures));

    $results = $walker->walk();
    $names = array_map(fn (ModuleInfo $m): string => $m->name, $results);

    expect(in_array('app/myapp', $names, true))->toBeTrue();
});

it('still indexes modules at any depth under the modules directory', function () use ($fixtures): void {
    $walker = new ModuleWalker(new ProjectPaths($fixtures));

    $results = $walker->walk();
    $names = array_map(fn (ModuleInfo $m): string => $m->name, $results);

    expect(in_array('local/level1', $names, true))->toBeTrue()
        ->and(in_array('local/deep', $names, true))->toBeTrue();
});

it('returns empty array when no modules exist', function (): void {
    $emptyRoot = sys_get_temp_dir() . '/marko-walker-empty-' . bin2hex(random_bytes(6));
    mkdir($emptyRoot, 0777, true);

    $walker = new ModuleWalker(new ProjectPaths($emptyRoot));

    expect($walker->walk())->toBeEmpty();

    rmdir($emptyRoot);
});

it('returns ModuleInfo with correctly parsed composer.json name', function () use ($fixtures): void {
    $walker = new ModuleWalker(new ProjectPaths($fixtures));

    $results = $walker->walk();
    $barInfo = null;
    foreach ($results as $info) {
        if ($info->name === 'foo/bar') {
            $barInfo = $info;
            break;
        }
    }

    expect($barInfo)->not->toBeNull()
        ->and($barInfo->name)->toBe('foo/bar')
        ->and($barInfo->path)->toBe($fixtures . '/vendor/foo/bar')
        ->and($barInfo->namespace)->toBe('Foo\\Bar\\');
});

it('returns ModuleInfo with module.php manifest when file exists', function () use ($fixtures): void {
    $walker = new ModuleWalker(new ProjectPaths($fixtures));

    $results = $walker->walk();
    $barInfo = null;
    foreach ($results as $info) {
        if ($info->name === 'foo/bar') {
            $barInfo = $info;
            break;
        }
    }

    expect($barInfo)->not->toBeNull()
        ->and($barInfo->manifest)->toBeArray()
        ->and($barInfo->manifest)->toHaveKey('bindings')
        ->and($barInfo->manifest)->toHaveKey('singletons')
        ->and($barInfo->manifest['singletons'])->toBe(['FooBarService']);
});

it('returns ModuleInfo with empty manifest when module.php is absent', function () use ($fixtures): void {
    $walker = new ModuleWalker(new ProjectPaths($fixtures));

    $results = $walker->walk();
    $bazInfo = null;
    foreach ($results as $info) {
        if ($info->name === 'foo/baz') {
            $bazInfo = $info;
            break;
        }
    }

    expect($bazInfo)->not->toBeNull()
        ->and($bazInfo->manifest)->toBe([]);
});

it('respects override priority app over modules over vendor when duplicates exist', function () use ($fixtures): void {
    $walker = new ModuleWalker(new ProjectPaths($fixtures));

    $results = $walker->walk();

    // 'acme/duplicate' exists in both vendor/acme/duplicate and app/duplicate
    // The app version should win, so path should be the app path
    $duplicateInfo = null;
    foreach ($results as $info) {
        if ($info->name === 'acme/duplicate') {
            $duplicateInfo = $info;
            break;
        }
    }

    // Confirm only one entry for the duplicate name
    $duplicateCount = count(array_filter(
        $results,
        fn (ModuleInfo $m): bool => $m->name === 'acme/duplicate',
    ));

    expect($duplicateInfo)->not->toBeNull()
        ->and($duplicateInfo->path)->toBe($fixtures . '/app/duplicate')
        ->and($duplicateCount)->toBe(1);
});

it('skips vendor packages that are not marked as Marko modules', function () use ($fixtures): void {
    $walker = new ModuleWalker(new ProjectPaths($fixtures));

    $names = array_map(fn (ModuleInfo $m): string => $m->name, $walker->walk());

    expect($names)->not->toContain('plain/library');
});

it('skips modules and app packages that are not marked as Marko modules', function (): void {
    $root = sys_get_temp_dir() . '/marko-walker-' . bin2hex(random_bytes(8));
    walkerWritePackage($root . '/modules/plain/x', 'plain/x', flagged: false, manifestCode: walkerMarkerManifest());
    walkerWritePackage($root . '/app/plain', 'app/plain', flagged: false, manifestCode: walkerMarkerManifest());

    try {
        $names = array_map(
            fn (ModuleInfo $m): string => $m->name,
            (new ModuleWalker(new ProjectPaths($root)))->walk(),
        );

        expect($names)->toBeEmpty()
            ->and(file_exists($root . '/modules/plain/x/executed.marker'))->toBeFalse()
            ->and(file_exists($root . '/app/plain/executed.marker'))->toBeFalse();
    } finally {
        walkerRemoveTree($root);
    }
});

it('recurses through an unflagged directory under modules to reach flagged modules below it', function (): void {
    $root = sys_get_temp_dir() . '/marko-walker-' . bin2hex(random_bytes(8));
    walkerWritePackage($root . '/modules/group', 'acme/group', flagged: false);
    walkerWritePackage($root . '/modules/group/child', 'acme/child', flagged: true);

    try {
        $names = array_map(
            fn (ModuleInfo $m): string => $m->name,
            (new ModuleWalker(new ProjectPaths($root)))->walk(),
        );

        expect($names)->toBe(['acme/child']);
    } finally {
        walkerRemoveTree($root);
    }
});

it('does not execute a module manifest nested inside another module', function (): void {
    $root = sys_get_temp_dir() . '/marko-walker-' . bin2hex(random_bytes(8));
    $blog = $root . '/modules/acme/blog';
    walkerWritePackage($blog, 'acme/blog', flagged: true, manifestCode: 'return [];');
    walkerWritePackage($blog . '/vendor/evil/pkg', 'evil/pkg', flagged: true, manifestCode: walkerMarkerManifest());

    try {
        (new ModuleWalker(new ProjectPaths($root)))->walk();

        expect(file_exists($blog . '/vendor/evil/pkg/executed.marker'))->toBeFalse();
    } finally {
        walkerRemoveTree($root);
    }
});

it('does not index packages inside a module\'s own vendor directory', function (): void {
    $root = sys_get_temp_dir() . '/marko-walker-' . bin2hex(random_bytes(8));
    $blog = $root . '/modules/acme/blog';
    walkerWritePackage($blog, 'acme/blog', flagged: true, manifestCode: 'return [];');
    walkerWritePackage($blog . '/vendor/evil/pkg', 'evil/pkg', flagged: true, manifestCode: 'return [];');

    try {
        $names = array_map(
            fn (ModuleInfo $m): string => $m->name,
            (new ModuleWalker(new ProjectPaths($root)))->walk(),
        );

        expect($names)->toContain('acme/blog')
            ->and($names)->not->toContain('evil/pkg');
    } finally {
        walkerRemoveTree($root);
    }
});

it('skips an unlistable module directory without raising a PHP error', function (): void {
    $root = sys_get_temp_dir() . '/codeindexer-walker-' . bin2hex(random_bytes(6));
    $locked = $root . '/modules/locked';
    mkdir($locked, 0755, true);
    walkerWritePackage($root . '/modules/open', 'acme/open', true);
    chmod($locked, 0000);

    $errors = [];
    set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
        $errors[] = $errstr;

        return true;
    });

    try {
        $names = array_map(
            fn (ModuleInfo $m): string => $m->name,
            (new ModuleWalker(new ProjectPaths($root)))->walk(),
        );
    } finally {
        restore_error_handler();
        chmod($locked, 0755);
        walkerRemoveTree($root);
    }

    expect($names)->toBe(['acme/open'])
        ->and($errors)->toBeEmpty();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can list any directory');
