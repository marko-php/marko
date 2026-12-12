<?php

declare(strict_types=1);

use Marko\CodeIndexer\Config\ConfigScanner;
use Marko\CodeIndexer\ValueObject\ConfigFileEntry;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;
use Marko\CodeIndexer\ValueObject\ModuleInfo;

$fixtures = __DIR__ . '/../../Fixtures/ConfigFixtures';

it('discovers config files in every module config directory', function () use ($fixtures): void {
    $scanner = new ConfigScanner();
    $module = new ModuleInfo('module-a', $fixtures . '/module-a', 'Marko\\ModuleA');

    $entries = $scanner->scan($module);

    expect($entries)->not->toBeEmpty()
        ->and(count($entries))->toBeGreaterThanOrEqual(2);
});

it(
    'records dynamic config files (non-static return) as diagnostics while still indexing known keys',
    function () use ($fixtures): void {
        $scanner = new ConfigScanner();
        $module = new ModuleInfo('module-c', $fixtures . '/module-c', 'Marko\\ModuleC');

        $entries = $scanner->scan($module);
        $diagnostics = $scanner->diagnostics();

        $keys = array_map(fn (ConfigKeyEntry $e): string => $e->key, $entries);
        $byKey = [];
        foreach ($entries as $entry) {
            $byKey[$entry->key] = $entry;
        }

        // dynamic.php returns a function call — no keys, but diagnostic recorded
        $diagnosticFiles = array_map(fn (array $d): string => basename($d['file']), $diagnostics);
        expect($diagnosticFiles)->toContain('dynamic.php');

        // partial.php has a mix — known keys indexed, dynamic value recorded as type='dynamic'
        expect($keys)->toContain('partial.driver')
                ->and($keys)->toContain('partial.port')
                ->and($keys)->toContain('partial.host')
                ->and($byKey['partial.port']->type)->toBe('dynamic')
                ->and($byKey['partial.port']->defaultValue)->toBeNull();
    },
);

it('does not include or eval config files — reads values via AST only', function (): void {
    $scannerSource = file_get_contents(
        dirname(__DIR__, 3) . '/src/Config/ConfigScanner.php',
    );

    expect(str_contains($scannerSource, 'include '))->toBeFalse()
        ->and(str_contains($scannerSource, 'include_once '))->toBeFalse()
        ->and(str_contains($scannerSource, 'require '))->toBeFalse()
        ->and(str_contains($scannerSource, 'require_once '))->toBeFalse()
        ->and(str_contains($scannerSource, 'eval('))->toBeFalse();
});

it('returns entries namespaced by the module name', function () use ($fixtures): void {
    $scanner = new ConfigScanner();
    $module = new ModuleInfo('module-a', $fixtures . '/module-a', 'Marko\\ModuleA');

    $entries = $scanner->scan($module);

    foreach ($entries as $entry) {
        expect($entry->module)->toBe('module-a');
    }
});

it('ignores config files with syntax errors and records them as warnings', function () use ($fixtures): void {
    $scanner = new ConfigScanner();
    $module = new ModuleInfo('module-d', $fixtures . '/module-d', 'Marko\\ModuleD');

    $entries = $scanner->scan($module);
    $diagnostics = $scanner->diagnostics();

    expect($entries)->toBeEmpty()
        ->and($diagnostics)->not->toBeEmpty()
        ->and($diagnostics[0]['file'])->toEndWith('broken.php')
        ->and($diagnostics[0]['error'])->not->toBeEmpty();
});

it('handles scoped config with default plus scopes cascade', function () use ($fixtures): void {
    $scanner = new ConfigScanner();
    $module = new ModuleInfo('module-b', $fixtures . '/module-b', 'Marko\\ModuleB');

    $entries = $scanner->scan($module);
    $keys = array_map(fn (ConfigKeyEntry $e): string => $e->key, $entries);

    expect($keys)->toContain('scoped.default.driver')
        ->and($keys)->toContain('scoped.default.table')
        ->and($keys)->toContain('scoped.scopes.tenant1.driver')
        ->and($keys)->toContain('scoped.scopes.tenant1.table');
});

it('records source file and line number for each top-level key', function () use ($fixtures): void {
    $scanner = new ConfigScanner();
    $module = new ModuleInfo('module-a', $fixtures . '/module-a', 'Marko\\ModuleA');

    $entries = $scanner->scan($module);
    $byKey = [];
    foreach ($entries as $entry) {
        $byKey[$entry->key] = $entry;
    }

    expect($byKey['mail.driver']->file)->toEndWith('mail.php')
        ->and($byKey['mail.driver']->line)->toBeGreaterThan(0)
        ->and($byKey['cache.driver']->file)->toEndWith('cache.php')
        ->and($byKey['cache.driver']->line)->toBeGreaterThan(0);
});

it('captures scalar default values with their types', function () use ($fixtures): void {
    $scanner = new ConfigScanner();
    $module = new ModuleInfo('module-a', $fixtures . '/module-a', 'Marko\\ModuleA');

    $entries = $scanner->scan($module);
    $byKey = [];
    foreach ($entries as $entry) {
        $byKey[$entry->key] = $entry;
    }

    expect($byKey['mail.driver']->defaultValue)->toBe('smtp')
        ->and($byKey['mail.driver']->type)->toBe('string')
        ->and($byKey['mail.port']->defaultValue)->toBe(587)
        ->and($byKey['mail.port']->type)->toBe('int')
        ->and($byKey['cache.ttl']->defaultValue)->toBe(3600)
        ->and($byKey['cache.ttl']->type)->toBe('int');
});

it('flattens nested arrays to dot-notation keys', function () use ($fixtures): void {
    $scanner = new ConfigScanner();
    $module = new ModuleInfo('module-a', $fixtures . '/module-a', 'Marko\\ModuleA');

    $entries = $scanner->scan($module);
    $keys = array_map(fn (ConfigKeyEntry $e): string => $e->key, $entries);

    expect($keys)->toContain('mail.driver')
        ->and($keys)->toContain('mail.from.address')
        ->and($keys)->toContain('mail.from.name');
});

it('skips an unreadable config file without raising a PHP error', function (): void {
    $root = sys_get_temp_dir() . '/codeindexer-config-' . bin2hex(random_bytes(6));
    mkdir($root . '/config', 0755, true);
    $file = $root . '/config/secret.php';
    file_put_contents($file, "<?php\nreturn ['a' => 1];\n");
    chmod($file, 0000);

    $errors = [];
    set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
        $errors[] = $errstr;

        return true;
    });

    try {
        $entries = (new ConfigScanner())->scanDirectory($root . '/config', 'test/module');
    } finally {
        restore_error_handler();
        chmod($file, 0644);
        unlink($file);
        rmdir($root . '/config');
        rmdir($root);
    }

    expect($entries)->toBeEmpty()
        ->and($errors)->toBeEmpty();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');

/**
 * Scan one config file written to a temporary folder, keyed by config key.
 *
 * @return array<string, ConfigKeyEntry>
 */
function configScannerSectionEntries(
    string $contents,
): array {
    $root = sys_get_temp_dir() . '/codeindexer-sections-' . bin2hex(random_bytes(8));
    mkdir($root . '/config', 0755, true);
    $file = $root . '/config/session.php';
    file_put_contents($file, $contents);

    try {
        $entries = (new ConfigScanner())->scanDirectory($root . '/config', 'test/module');
    } finally {
        unlink($file);
        rmdir($root . '/config');
        rmdir($root);
    }

    $byKey = [];
    foreach ($entries as $entry) {
        $byKey[$entry->key] = $entry;
    }

    return $byKey;
}

it('indexes an array value as a config key', function (): void {
    $entries = configScannerSectionEntries(
        "<?php\nreturn [\n    'cookie' => [\n        'name' => 'sid',\n    ],\n];\n",
    );

    expect($entries)->toHaveKey('session.cookie')
        ->and($entries['session.cookie']->type)->toBe('array')
        ->and($entries['session.cookie']->defaultValue)->toBeNull()
        ->and($entries['session.cookie']->module)->toBe('test/module')
        ->and($entries['session.cookie']->line)->toBe(3)
        ->and($entries['session.cookie']->file)->toBe($entries['session.cookie.name']->file)
        ->and($entries['session.cookie.name']->type)->toBe('string')
        ->and($entries['session.cookie.name']->defaultValue)->toBe('sid');
});

it('indexes empty and list arrays as config keys', function (): void {
    $entries = configScannerSectionEntries(
        "<?php\nreturn [\n    'empty' => [],\n    'list' => ['a', 'b'],\n];\n",
    );

    expect(array_keys($entries))->toBe(['session.empty', 'session.list'])
        ->and($entries['session.empty']->type)->toBe('array')
        ->and($entries['session.list']->type)->toBe('array')
        ->and($entries['session.list']->defaultValue)->toBeNull();
});

it('indexes nested sections at every depth and keeps the keys inside them', function (): void {
    $entries = configScannerSectionEntries(
        "<?php\nreturn [\n    'a' => [\n        'b' => [\n            'c' => [\n                'd' => 1,\n            ],\n        ],\n    ],\n];\n",
    );

    expect(array_keys($entries))->toBe(['session.a', 'session.a.b', 'session.a.b.c', 'session.a.b.c.d'])
        ->and($entries['session.a']->type)->toBe('array')
        ->and($entries['session.a.b']->type)->toBe('array')
        ->and($entries['session.a.b.c']->type)->toBe('array')
        ->and($entries['session.a.b.c']->line)->toBe(5)
        ->and($entries['session.a.b.c.d']->type)->toBe('int')
        ->and($entries['session.a.b.c.d']->defaultValue)->toBe(1);
});

it('adds no key for the array a config file returns', function (): void {
    $entries = configScannerSectionEntries("<?php\nreturn ['driver' => 'file'];\n");

    expect(array_keys($entries))->toBe(['session.driver']);
});

/**
 * The prefixes that the scanner cannot list the keys of in one config file written to a
 * temporary folder, as `mail` and `mail.from`. The file is named mail.php.
 *
 * @return list<string>
 */
function configScannerOpenPrefixes(
    string $contents,
): array {
    $root = sys_get_temp_dir() . '/codeindexer-open-' . bin2hex(random_bytes(8));
    mkdir($root . '/config', 0755, true);
    $file = $root . '/config/mail.php';
    file_put_contents($file, $contents);

    try {
        $files = (new ConfigScanner())->scanFilesInDirectory($root . '/config', 'test/module');
    } finally {
        unlink($file);
        rmdir($root . '/config');
        rmdir($root);
    }

    expect($files)->toHaveCount(1);

    return $files[0]->openPrefixes;
}

it('marks the whole file open when it has a parse error', function (): void {
    expect(configScannerOpenPrefixes("<?php\nreturn ['a' => ;\n"))->toBe(['mail']);
});

it('marks the whole file open when the return value is not an array literal', function (): void {
    expect(configScannerOpenPrefixes("<?php\nreturn array_merge(['a' => 1], ['b' => 2]);\n"))->toBe(['mail'])
        ->and(configScannerOpenPrefixes("<?php\nreturn \$settings;\n"))->toBe(['mail'])
        ->and(configScannerOpenPrefixes("<?php\nreturn;\n"))->toBe(['mail']);
});

it('marks the whole file open when there is no return at the top level', function (): void {
    expect(configScannerOpenPrefixes("<?php\n\$config = ['a' => 1];\n"))->toBe(['mail'])
        ->and(configScannerOpenPrefixes(''))->toBe(['mail'])
        ->and(configScannerOpenPrefixes("<?php\n"))->toBe(['mail']);
});

it('marks the whole file open when a statement before the return could return something else', function (): void {
    $statements = [
        'if' => 'if (PHP_OS === "Linux") { return ["a" => 1]; }',
        'switch' => 'switch ($mode) { case 1: return ["a" => 1]; }',
        'try' => 'try { return ["a" => 1]; } catch (Throwable) {}',
        'foreach' => 'foreach ($items as $item) { return ["a" => 1]; }',
        'for' => 'for ($i = 0; $i < 1; $i++) { return ["a" => 1]; }',
        'while' => 'while (true) { return ["a" => 1]; }',
        'do while' => 'do { return ["a" => 1]; } while (true);',
        'block' => '{ return ["a" => 1]; }',
    ];

    foreach ($statements as $name => $statement) {
        expect(configScannerOpenPrefixes("<?php\n$statement\nreturn ['b' => 2];\n"))->toBe(['mail'], $name);
    }
});

it('still indexes the keys of a return that follows an uncertain statement', function (): void {
    $entries = configScannerSectionEntries(
        "<?php\nif (PHP_OS === 'Linux') {\n    return ['a' => 1];\n}\nreturn ['b' => 2];\n",
    );

    expect(array_keys($entries))->toBe(['session.b']);
});

it('keeps the file closed when only declarations and expressions come before the return', function (): void {
    expect(configScannerOpenPrefixes(
        "<?php\ndeclare(strict_types=1);\n\nuse Marko\\Config\\Env;\n\$driver = Env::get('X');\nmb_internal_encoding('UTF-8');\n\nreturn ['b' => 2];\n",
    ))->toBeEmpty();
});

it('marks a section open when it has a spread', function (): void {
    expect(configScannerOpenPrefixes("<?php\nreturn [...\$base, 'a' => 1];\n"))->toBe(['mail'])
        ->and(configScannerOpenPrefixes("<?php\nreturn ['from' => [...\$base, 'a' => 1], 'b' => 2];\n"))
        ->toBe(['mail.from'])
        ->and(configScannerOpenPrefixes("<?php\nreturn ['a' => ['b' => ['c' => [...\$base]]]];\n"))
        ->toBe(['mail.a.b.c']);
});

it('marks a section open when a key is not a string or integer literal', function (): void {
    $keys = [
        'constant' => 'MAIL_KEY',
        'class constant' => 'Mail::KEY',
        'call' => 'key()',
        'negative number' => '-1',
        'variable' => '$key',
        'float' => '1.5',
        'bool' => 'true',
        'concatenation' => "'a' . \$b",
    ];

    foreach ($keys as $name => $key) {
        expect(configScannerOpenPrefixes("<?php\nreturn ['from' => [$key => 1, 'b' => 2]];\n"))
            ->toBe(['mail.from'], $name);
    }
});

it('marks a section open when an item has no key', function (): void {
    expect(configScannerOpenPrefixes("<?php\nreturn ['to' => ['a@example.com', 'b@example.com'], 'b' => 2];\n"))
        ->toBe(['mail.to'])
        ->and(configScannerOpenPrefixes("<?php\nreturn ['a', 'b' => 2];\n"))->toBe(['mail'])
        ->and(configScannerOpenPrefixes("<?php\nreturn ['to' => ['x' => 1, 'y']];\n"))->toBe(['mail.to'])
        ->and(configScannerOpenPrefixes("<?php\nreturn ['to' => []];\n"))->toBeEmpty();
});

it('marks the whole file open when it cannot be read', function (): void {
    $root = sys_get_temp_dir() . '/codeindexer-unreadable-' . bin2hex(random_bytes(8));
    mkdir($root . '/config', 0755, true);
    $file = $root . '/config/mail.php';
    file_put_contents($file, "<?php\nreturn ['a' => 1];\n");
    chmod($file, 0000);

    try {
        $files = (new ConfigScanner())->scanFilesInDirectory($root . '/config', 'test/module');
    } finally {
        chmod($file, 0644);
        unlink($file);
        rmdir($root . '/config');
        rmdir($root);
    }

    expect($files)->toHaveCount(1)
        ->and($files[0]->openPrefixes)->toBe(['mail']);
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');

it('records the diagnostics of a file once, however often it is scanned', function (): void {
    $root = sys_get_temp_dir() . '/codeindexer-twice-' . bin2hex(random_bytes(8));
    mkdir($root . '/config', 0755, true);
    file_put_contents($root . '/config/broken.php', "<?php\nreturn ['a' => ;\n");
    file_put_contents($root . '/config/dynamic.php', "<?php\nreturn array_merge([], []);\n");
    $scanner = new ConfigScanner();

    try {
        $scanner->scanDirectory($root . '/config', 'test/module');
        $scanner->scanFilesInDirectory($root . '/config', 'test/module');
    } finally {
        unlink($root . '/config/broken.php');
        unlink($root . '/config/dynamic.php');
        rmdir($root . '/config');
        rmdir($root);
    }

    expect(array_map(fn (array $d): string => basename($d['file']), $scanner->diagnostics()))
        ->toBe(['broken.php', 'dynamic.php']);
});

it('records every config file, also one whose keys are all listed', function (): void {
    $root = sys_get_temp_dir() . '/codeindexer-files-' . bin2hex(random_bytes(8));
    mkdir($root . '/config', 0755, true);
    file_put_contents($root . '/config/empty.php', "<?php\nreturn [];\n");
    file_put_contents($root . '/config/full.php', "<?php\nreturn ['a' => ['b' => 1]];\n");

    try {
        $files = (new ConfigScanner())->scanFilesInDirectory($root . '/config', 'test/module');
    } finally {
        unlink($root . '/config/empty.php');
        unlink($root . '/config/full.php');
        rmdir($root . '/config');
        rmdir($root);
    }

    expect($files)->toHaveCount(2)
        ->and($files[0])->toEqual(new ConfigFileEntry('empty', 'test/module', $root . '/config/empty.php'))
        ->and($files[1])->toEqual(new ConfigFileEntry('full', 'test/module', $root . '/config/full.php'));
});
