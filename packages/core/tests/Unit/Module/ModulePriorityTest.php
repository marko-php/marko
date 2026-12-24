<?php

declare(strict_types=1);

use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;

it('orders modules by source and then by load order', function (): void {
    $loadOrder = [
        new ModuleManifest('app/first', '1.0.0', source: 'app'),
        new ModuleManifest('vendor/first', '1.0.0', source: 'vendor'),
        new ModuleManifest('x/first', '1.0.0', source: 'modules'),
        new ModuleManifest('vendor/second', '1.0.0', source: 'vendor'),
        new ModuleManifest('app/second', '1.0.0', source: 'app'),
        new ModuleManifest('unknown/source', '1.0.0', source: 'elsewhere'),
        new ModuleManifest('x/second', '1.0.0', source: 'modules'),
        new ModuleManifest('no/source', '1.0.0'),
    ];

    $ordered = new ModulePriority()->order($loadOrder);

    expect(array_map(fn (ModuleManifest $module): string => $module->name, $ordered))->toBe([
        'vendor/first',
        'vendor/second',
        'unknown/source',
        'no/source',
        'x/first',
        'x/second',
        'app/first',
        'app/second',
    ]);
});

it('orders modules highest source first and then by load order', function (): void {
    $loadOrder = [
        new ModuleManifest('app/first', '1.0.0', source: 'app'),
        new ModuleManifest('vendor/first', '1.0.0', source: 'vendor'),
        new ModuleManifest('x/first', '1.0.0', source: 'modules'),
        new ModuleManifest('vendor/second', '1.0.0', source: 'vendor'),
        new ModuleManifest('app/second', '1.0.0', source: 'app'),
        new ModuleManifest('unknown/source', '1.0.0', source: 'elsewhere'),
        new ModuleManifest('x/second', '1.0.0', source: 'modules'),
        new ModuleManifest('no/source', '1.0.0'),
    ];

    $ordered = new ModulePriority()->highestFirst($loadOrder);

    expect(array_map(fn (ModuleManifest $module): string => $module->name, $ordered))->toBe([
        'app/first',
        'app/second',
        'x/first',
        'x/second',
        'vendor/first',
        'vendor/second',
        'unknown/source',
        'no/source',
    ]);
});
