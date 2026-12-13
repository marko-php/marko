<?php

declare(strict_types=1);

use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\CodeIndexer\ValueObject\TemplateEntry;
use Marko\CodeIndexer\Views\TemplateScanner;

$fixtures = __DIR__ . '/../../Fixtures/TemplateFixtures';

it('discovers templates in resources/views/ across every module', function () use ($fixtures): void {
    $scanner = new TemplateScanner();
    $module = new ModuleInfo(
        name: 'module-a',
        path: $fixtures . '/module-a',
        namespace: 'ModuleA',
    );

    $entries = $scanner->scan($module);

    expect($entries)->toBeArray()
        ->and(count($entries))->toBe(3);
});

it('produces entries keyed by module::template name', function () use ($fixtures): void {
    $scanner = new TemplateScanner();
    $module = new ModuleInfo(
        name: 'module-a',
        path: $fixtures . '/module-a',
        namespace: 'ModuleA',
    );

    $entries = $scanner->scan($module);
    $names = array_map(fn (TemplateEntry $e): string => $e->moduleName, $entries);

    expect($names)->each->toBe('module-a');
});

it('supports nested template names like posts/index', function () use ($fixtures): void {
    $scanner = new TemplateScanner();
    $module = new ModuleInfo(
        name: 'module-a',
        path: $fixtures . '/module-a',
        namespace: 'ModuleA',
    );

    $entries = $scanner->scan($module);
    $templateNames = array_map(fn (TemplateEntry $e): string => $e->templateName, $entries);

    expect(in_array('posts/index', $templateNames, true))->toBeTrue()
        ->and(in_array('posts/show', $templateNames, true))->toBeTrue();
});

it('records absolute file path for each template', function () use ($fixtures): void {
    $scanner = new TemplateScanner();
    $module = new ModuleInfo(
        name: 'module-a',
        path: $fixtures . '/module-a',
        namespace: 'ModuleA',
    );

    $entries = $scanner->scan($module);
    $indexEntry = array_first(
        array_filter($entries, fn (TemplateEntry $e): bool => $e->templateName === 'index'),
    );

    expect($indexEntry->absolutePath)->toBe($fixtures . '/module-a/resources/views/index.latte');
});

it('handles multiple template extensions when configured', function () use ($fixtures): void {
    $scanner = new TemplateScanner(extensions: ['latte', 'twig']);
    $moduleD = new ModuleInfo(
        name: 'module-d',
        path: $fixtures . '/module-d',
        namespace: 'ModuleD',
    );

    $entries = $scanner->scan($moduleD);

    expect(count($entries))->toBe(1)
        ->and($entries[0]->extension)->toBe('twig')
        ->and($entries[0]->templateName)->toBe('page');
});

it('returns empty when a module has no resources/views directory', function () use ($fixtures): void {
    $scanner = new TemplateScanner();
    $module = new ModuleInfo(
        name: 'module-c',
        path: $fixtures . '/module-c',
        namespace: 'ModuleC',
    );

    $entries = $scanner->scan($module);

    expect($entries)->toBeEmpty();
});

it('indexes twig templates', function () use ($fixtures): void {
    $scanner = new TemplateScanner();
    $moduleD = new ModuleInfo(
        name: 'module-d',
        path: $fixtures . '/module-d',
        namespace: 'ModuleD',
    );

    $entries = $scanner->scan($moduleD);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->extension)->toBe('twig')
        ->and($entries[0]->templateName)->toBe('page');
});

it('lists the templates of a module in path order', function (): void {
    $module = sys_get_temp_dir() . '/marko-template-scanner-' . bin2hex(random_bytes(8));
    $names = [];

    foreach (range(1, 40) as $number) {
        $names[] = "page-$number";
        $names[] = "nested/page-$number";
    }

    shuffle($names);
    mkdir("$module/resources/views/nested", 0755, true);

    foreach ($names as $name) {
        file_put_contents("$module/resources/views/$name.latte", '');
    }

    $paths = array_map(
        fn (TemplateEntry $entry): string => $entry->absolutePath,
        new TemplateScanner()->scan(new ModuleInfo(name: 'acme/web', path: $module, namespace: 'Acme\Web')),
    );
    $expected = $paths;
    sort($expected);

    foreach ($names as $name) {
        unlink("$module/resources/views/$name.latte");
    }

    rmdir("$module/resources/views/nested");
    rmdir("$module/resources/views");
    rmdir($module . '/resources');
    rmdir($module);

    expect($paths)->toHaveCount(80)
        ->and($paths)->toBe($expected);
});
