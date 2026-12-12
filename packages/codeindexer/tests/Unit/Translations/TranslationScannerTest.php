<?php

declare(strict_types=1);

use Marko\CodeIndexer\Translations\TranslationScanner;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\CodeIndexer\ValueObject\TranslationEntry;

$fixtures = __DIR__ . '/../../Fixtures/TranslationFixtures';

it('discovers translation files across locales in every module', function () use ($fixtures): void {
    $scanner = new TranslationScanner();
    $module = new ModuleInfo('module-blog', $fixtures . '/module-blog', 'Marko\\Blog');

    $entries = $scanner->scan($module);

    expect($entries)->not->toBeEmpty()
        ->and(count($entries))->toBeGreaterThanOrEqual(2);
});

it('flattens nested translation arrays to dot notation', function () use ($fixtures): void {
    $scanner = new TranslationScanner();
    $module = new ModuleInfo('module-blog', $fixtures . '/module-blog', 'Marko\\Blog');

    $entries = $scanner->scan($module);
    $keys = array_map(fn (TranslationEntry $e): string => $e->key, $entries);

    expect($keys)->toContain('messages.welcome')
        ->and($keys)->toContain('messages.posts.title')
        ->and($keys)->toContain('messages.posts.list.empty');
});

it('captures namespace when translations live under a namespaced module', function () use ($fixtures): void {
    $scanner = new TranslationScanner();
    $module = new ModuleInfo('module-blog', $fixtures . '/module-blog', 'Marko\\Blog');

    $entries = $scanner->scan($module);

    foreach ($entries as $entry) {
        expect($entry->namespace)->toBe('module-blog');
    }
});

it('records source file and line for each top-level key', function () use ($fixtures): void {
    $scanner = new TranslationScanner();
    $module = new ModuleInfo('module-blog', $fixtures . '/module-blog', 'Marko\\Blog');

    $entries = $scanner->scan($module);
    $byKey = [];
    foreach ($entries as $entry) {
        $byKey[$entry->key . ':' . $entry->locale] = $entry;
    }

    expect($byKey['messages.welcome:en']->file)->toEndWith('messages.php')
        ->and($byKey['messages.welcome:en']->line)->toBeGreaterThan(0);
});

it('returns empty for modules without resources/translations', function () use ($fixtures): void {
    $scanner = new TranslationScanner();
    $module = new ModuleInfo('module-noop', $fixtures . '/module-noop', 'Marko\\Noop');

    $entries = $scanner->scan($module);

    expect($entries)->toBeEmpty();
});

it('groups entries by locale for fallback-aware completion', function () use ($fixtures): void {
    $scanner = new TranslationScanner();
    $module = new ModuleInfo('module-blog', $fixtures . '/module-blog', 'Marko\\Blog');

    $entries = $scanner->scan($module);

    $enEntries = array_filter($entries, fn (TranslationEntry $e): bool => $e->locale === 'en');
    $esEntries = array_filter($entries, fn (TranslationEntry $e): bool => $e->locale === 'es');

    expect($enEntries)->not->toBeEmpty()
        ->and($esEntries)->not->toBeEmpty();
});

it('skips an unreadable translation file without raising a PHP error', function (): void {
    $root = sys_get_temp_dir() . '/codeindexer-translations-' . uniqid();
    $localeDir = $root . '/resources/translations/en';
    mkdir($localeDir, 0755, true);
    $file = $localeDir . '/messages.php';
    file_put_contents($file, "<?php\nreturn ['hello' => 'Hello'];\n");
    chmod($file, 0000);

    $errors = [];
    set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
        $errors[] = $errstr;

        return true;
    });

    try {
        $entries = (new TranslationScanner())->scan(new ModuleInfo('test/module', $root, 'Test\\Module'));
    } finally {
        restore_error_handler();
        chmod($file, 0644);
        unlink($file);
        rmdir($localeDir);
        rmdir($root . '/resources/translations');
        rmdir($root . '/resources');
        rmdir($root);
    }

    expect($entries)->toBeEmpty()
        ->and($errors)->toBeEmpty();
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');
