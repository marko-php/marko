<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Plugin\SwitchResolver;

use Closure;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Plugin\PluginSwitchResolver;
use Marko\Core\Plugin\PluginSwitchStatement;

const PLUGIN = 'Acme\Gifts\Plugin\GiftNotePlugin';
const TARGET = 'Acme\Checkout\OrderService';

/**
 * A statement about the whole plugin, or about one method of the target when a method is given.
 */
function switchStatement(
    string $module,
    bool $enabled,
    ?string $method = null,
    string $source = 'vendor',
): PluginSwitchStatement {
    return new PluginSwitchStatement(
        module: $module,
        source: $source,
        pluginClass: PLUGIN,
        enabled: $enabled,
        targetClass: $method === null ? null : TARGET,
        method: $method,
    );
}

/**
 * @param array<PluginSwitchStatement> $statements
 * @return array{enabled: bool, switchedBy: ?string}
 */
function stateOn(
    array $statements,
    string $method = 'place',
): array {
    return new PluginSwitchResolver()->resolve($statements, PLUGIN, TARGET, $method);
}

it('reports a plugin with no statement as on with no deciding module', function (): void {
    expect(stateOn([]))->toBe(['enabled' => true, 'switchedBy' => null]);
});

it('turns a plugin off for one method or for every method', function (): void {
    $oneMethod = [switchStatement('acme/checkout', enabled: false, method: 'place')];
    $everyMethod = [switchStatement('acme/checkout', enabled: false)];
    $otherPlugin = [new PluginSwitchStatement('acme/checkout', 'vendor', 'Acme\OtherPlugin', false)];
    $off = ['enabled' => false, 'switchedBy' => 'acme/checkout'];
    $untouched = ['enabled' => true, 'switchedBy' => null];

    expect(stateOn($oneMethod))->toBe($off)
        ->and(stateOn($oneMethod, 'cancel'))->toBe($untouched)
        ->and(stateOn($everyMethod))->toBe($off)
        ->and(stateOn($everyMethod, 'cancel'))->toBe($off)
        ->and(stateOn($otherPlugin))->toBe($untouched);
});

it('lets a higher tier turn a plugin back on', function (): void {
    $statements = [
        switchStatement('acme/checkout', enabled: false),
        switchStatement('app/store', enabled: true, source: 'app'),
        switchStatement('shop/gifts', enabled: false, source: 'modules'),
    ];

    expect(stateOn($statements))->toBe(['enabled' => true, 'switchedBy' => 'app/store']);
});

it('lets a whole-plugin statement of a higher tier beat a per-method one of a lower tier', function (): void {
    $statements = [
        switchStatement('acme/checkout', enabled: true, method: 'place'),
        switchStatement('app/store', enabled: false, source: 'app'),
    ];

    expect(stateOn($statements))->toBe(['enabled' => false, 'switchedBy' => 'app/store']);
});

it('lets a per-method statement beat a whole-plugin one of the same module', function (): void {
    $statements = [
        switchStatement('acme/checkout', enabled: false),
        switchStatement('acme/checkout', enabled: true, method: 'place'),
    ];

    expect(stateOn($statements))->toBe(['enabled' => true, 'switchedBy' => 'acme/checkout'])
        ->and(stateOn($statements, 'cancel'))->toBe(['enabled' => false, 'switchedBy' => 'acme/checkout']);
});

it('throws when two modules of one tier disagree', function (): void {
    // "Off everywhere, on for place()" against "off everywhere"
    $statements = [
        switchStatement('acme/checkout', enabled: false),
        switchStatement('acme/checkout', enabled: true, method: 'place'),
        switchStatement('globex/gifts', enabled: false),
    ];
    $settled = [...$statements, switchStatement('app/store', enabled: true, source: 'app')];

    expect(fn () => stateOn($statements))->toThrow(function (PluginException $e): void {
        expect($e->getMessage())
            ->toContain('acme/checkout, globex/gifts')
            ->toContain(PLUGIN)
            ->toContain(TARGET . '::place()')
            ->and($e->getSuggestion())->toContain('higher tier');
    })
        ->and(stateOn($statements, 'cancel'))->toBe(['enabled' => false, 'switchedBy' => 'acme/checkout'])
        ->and(stateOn($settled))->toBe(['enabled' => true, 'switchedBy' => 'app/store']);
});

it('throws when one module turns the same plugin on and off at the same level', function (): void {
    $everywhere = [
        switchStatement('app/store', enabled: false, source: 'app'),
        switchStatement('app/store', enabled: true, source: 'app'),
    ];
    $oneMethod = [
        switchStatement('app/store', enabled: false, method: 'place', source: 'app'),
        switchStatement('app/store', enabled: true, method: 'place', source: 'app'),
    ];
    // The per-method statement would decide, but the module still contradicts itself
    $overridden = [...$everywhere, switchStatement('app/store', enabled: true, method: 'place', source: 'app')];
    $settled = [
        switchStatement('acme/checkout', enabled: false),
        switchStatement('acme/checkout', enabled: true),
        switchStatement('app/store', enabled: true, source: 'app'),
    ];
    $throwsNaming = fn (string $keys): Closure => function (PluginException $e) use ($keys): void {
        expect($e->getMessage())
            ->toContain("Module 'app/store'")
            ->toContain(PLUGIN)
            ->toContain(TARGET . '::place()')
            ->and($e->getSuggestion())->toContain($keys);
    };

    expect(fn () => stateOn($everywhere))->toThrow($throwsNaming("'disabledPlugins' or from 'enabledPlugins'"))
        ->and(fn () => stateOn($oneMethod))->toThrow($throwsNaming("'disabled' or from 'enabled'"))
        ->and(fn () => stateOn($overridden))->toThrow($throwsNaming("'disabledPlugins' or from 'enabledPlugins'"))
        ->and(stateOn($settled))->toBe(['enabled' => true, 'switchedBy' => 'app/store']);
});
