<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Plugin\ListResolver;

use Marko\Core\Exceptions\PluginException;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Core\Plugin\PluginListResolver;
use Marko\Core\Plugin\PluginListStatement;
use PHPUnit\Framework\Assert;

const TARGET = 'Acme\Checkout\OrderService';

function listStatement(
    string $module,
    string $source,
    string $timing = 'before',
): PluginListStatement {
    return new PluginListStatement(
        module: $module,
        source: $source,
        targetClass: TARGET,
        method: 'place',
        timing: $timing,
        plugins: [OtherPlugins::class],
    );
}

it('returns the only list for a method', function (): void {
    $list = listStatement('acme/checkout', 'vendor');

    $resolved = new PluginListResolver()->resolve([$list]);

    expect($resolved[TARGET]['place']['before']['winner'])->toBe($list)
        ->and($resolved[TARGET]['place']['before']['replaced'])->toBeEmpty();
});

it('lets a list in app replace one in modules and vendor', function (): void {
    $app = listStatement('app/store', 'app');

    $resolved = new PluginListResolver()->resolve([
        listStatement('acme/checkout', 'vendor'),
        $app,
        listStatement('shop/gifts', 'modules'),
    ]);

    expect($resolved[TARGET]['place']['before']['winner'])->toBe($app);
});

it('returns the lists that the winning one replaces', function (): void {
    $vendor = listStatement('acme/checkout', 'vendor');
    $app = listStatement('app/store', 'app');
    $modules = listStatement('shop/gifts', 'modules');

    $resolved = new PluginListResolver()->resolve([$vendor, $app, $modules]);

    expect($resolved[TARGET]['place']['before']['replaced'])->toBe([$vendor, $modules]);
});

it('keeps before and after lists of one method separate', function (): void {
    $before = listStatement('acme/checkout', 'vendor');
    $after = listStatement('app/store', 'app', 'after');

    $resolved = new PluginListResolver()->resolve([$before, $after]);

    expect($resolved[TARGET]['place']['before'])->toBe(['winner' => $before, 'replaced' => []])
        ->and($resolved[TARGET]['place']['after'])->toBe(['winner' => $after, 'replaced' => []]);
});

it('throws when two modules of the winning tier list the same method and timing', function (): void {
    $statements = [
        listStatement('acme/checkout', 'vendor'),
        listStatement('globex/gifts', 'vendor'),
        listStatement('initech/loyalty', 'vendor'),
    ];

    try {
        new PluginListResolver()->resolve($statements);
        Assert::fail('Expected a PluginException');
    } catch (PluginException $e) {
        expect($e->getMessage())
            ->toContain("'before'")
            ->toContain(TARGET . '::place()')
            ->toContain('acme/checkout, globex/gifts, initech/loyalty')
            ->and($e->getContext())->toContain(TARGET . '::place()')
            ->and($e->getSuggestion())->toContain('higher');
    }
});

it('does not throw for a tie in a lower tier that a higher list settles', function (): void {
    $first = listStatement('acme/checkout', 'vendor');
    $second = listStatement('globex/gifts', 'vendor');
    $app = listStatement('app/store', 'app');

    $resolved = new PluginListResolver()->resolve([$first, $second, $app]);

    expect($resolved[TARGET]['place']['before'])->toBe(['winner' => $app, 'replaced' => [$first, $second]]);
});

it('throws when one module has two lists for the same target through a Preference', function (): void {
    // The reader keys both by the replacement, so they arrive as two statements of one module
    $statements = [
        listStatement('app/store', 'app'),
        listStatement('app/store', 'app'),
    ];

    try {
        new PluginListResolver()->resolve($statements);
        Assert::fail('Expected a PluginException');
    } catch (PluginException $e) {
        expect($e->getMessage())
            ->toContain("Module 'app/store'")
            ->toContain("two 'before' lists")
            ->toContain(TARGET . '::place()')
            ->and($e->getSuggestion())->toContain('Preference')
            ->toContain('one list');
    }
});
