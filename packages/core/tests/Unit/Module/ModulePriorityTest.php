<?php

declare(strict_types=1);

use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;

it('orders modules by source and then by load order', function (): void {
    $loadOrder = [
        new ModuleManifest(name: 'app/first', version: '1.0.0', source: 'app'),
        new ModuleManifest(name: 'vendor/first', version: '1.0.0', source: 'vendor'),
        new ModuleManifest(name: 'x/first', version: '1.0.0', source: 'modules'),
        new ModuleManifest(name: 'vendor/second', version: '1.0.0', source: 'vendor'),
        new ModuleManifest(name: 'app/second', version: '1.0.0', source: 'app'),
        new ModuleManifest(name: 'unknown/source', version: '1.0.0', source: 'elsewhere'),
        new ModuleManifest(name: 'x/second', version: '1.0.0', source: 'modules'),
        new ModuleManifest(name: 'no/source', version: '1.0.0'),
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
        new ModuleManifest(name: 'app/first', version: '1.0.0', source: 'app'),
        new ModuleManifest(name: 'vendor/first', version: '1.0.0', source: 'vendor'),
        new ModuleManifest(name: 'x/first', version: '1.0.0', source: 'modules'),
        new ModuleManifest(name: 'vendor/second', version: '1.0.0', source: 'vendor'),
        new ModuleManifest(name: 'app/second', version: '1.0.0', source: 'app'),
        new ModuleManifest(name: 'unknown/source', version: '1.0.0', source: 'elsewhere'),
        new ModuleManifest(name: 'x/second', version: '1.0.0', source: 'modules'),
        new ModuleManifest(name: 'no/source', version: '1.0.0'),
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
