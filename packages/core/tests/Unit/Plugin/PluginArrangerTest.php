<?php

declare(strict_types=1);

namespace Marko\Core\Tests\Unit\Plugin\Arranger;

use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Core\Plugin\PluginArrangement;
use Marko\Core\Plugin\PluginArranger;
use Marko\Core\Plugin\PluginChainEntry;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginDiscovery;

class ArrangerOrderService
{
    public function place(): void {}

    public function cancel(): void {}
}

class ArrangerPriorityOrderService extends ArrangerOrderService {}

class ArrangerUnrelatedService
{
    public function place(): void {}
}

#[Plugin(target: ArrangerPriorityOrderService::class)]
class ArrangerPriorityPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerEmptyPlugin {}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerTrackingPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before(method: 'place')]
    public function beforePlace(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    #[After(method: 'place')]
    public function afterPlace(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerTwoMethodPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function cancel(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerFraudPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerGiftNotePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerLoyaltyPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerReserveStockPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function place(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerAuditPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After]
    public function place(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerMailPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After]
    public function place(): void {}
}

#[Plugin(target: ArrangerOrderService::class)]
class ArrangerReceiptPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After]
    public function place(): void {}
}

function arrangerModule(
    string $name,
    string $source,
    array $plugins = [],
    array $disabledPlugins = [],
): ModuleManifest {
    return new ModuleManifest(
        name: $name,
        version: '1.0.0',
        source: $source,
        plugins: $plugins,
        disabledPlugins: $disabledPlugins,
    );
}

/**
 * @param array<ModuleManifest> $modules
 * @param array<string, array<class-string>> $pluginClasses Keyed by module name
 */
function arrange(
    array $modules,
    array $pluginClasses,
    ?PreferenceRegistry $preferenceRegistry = null,
): PluginArrangement {
    return new PluginArranger()->arrange(
        $modules,
        array_map(
            fn (array $classes): array => array_map(new PluginDiscovery()->parsePluginClass(...), $classes),
            $pluginClasses,
        ),
        $preferenceRegistry ?? new PreferenceRegistry(),
    );
}

/**
 * @return list<class-string>
 */
function chainClasses(
    PluginArrangement $arrangement,
    string $timing = 'before',
    string $targetClass = ArrangerOrderService::class,
): array {
    return array_map(
        fn (PluginChainEntry $entry): string => $entry->pluginClass,
        $arrangement->chains[$targetClass]['place'][$timing] ?? [],
    );
}

it('orders plugins without a list by tier, module load order, then class name', function (): void {
    $arrangement = arrange(
        [
            arrangerModule('app/store', 'app'),
            arrangerModule('acme/checkout', 'vendor'),
            arrangerModule('acme/gifts', 'vendor'),
        ],
        [
            'app/store' => [ArrangerFraudPlugin::class],
            'acme/checkout' => [ArrangerReserveStockPlugin::class],
            'acme/gifts' => [ArrangerLoyaltyPlugin::class, ArrangerGiftNotePlugin::class],
        ],
    );

    $expected = [
        ArrangerReserveStockPlugin::class,
        ArrangerGiftNotePlugin::class,
        ArrangerLoyaltyPlugin::class,
        ArrangerFraudPlugin::class,
    ];

    expect(chainClasses($arrangement))->toBe($expected)
        ->and($arrangement->positions(ArrangerOrderService::class, 'place', 'before'))
        ->toBe(array_flip($expected))
        ->and(array_column($arrangement->definitions, 'pluginClass'))->toBe($expected)
        ->and($arrangement->chains[ArrangerOrderService::class]['place']['before'][0])
        ->toEqual(new PluginChainEntry(ArrangerReserveStockPlugin::class, 'acme/checkout', enabled: true));
});

it('runs unnamed plugins at the marker and named ones where the list puts them', function (): void {
    $arrangement = arrange(
        [
            arrangerModule('acme/checkout', 'vendor'),
            arrangerModule('acme/gifts', 'vendor'),
            arrangerModule('app/store', 'app', plugins: [
                ArrangerOrderService::class => [
                    'place' => [
                        'before' => [ArrangerReserveStockPlugin::class, OtherPlugins::class, ArrangerFraudPlugin::class],
                    ],
                ],
            ]),
        ],
        [
            'acme/checkout' => [ArrangerFraudPlugin::class, ArrangerReserveStockPlugin::class],
            'acme/gifts' => [ArrangerLoyaltyPlugin::class, ArrangerGiftNotePlugin::class],
        ],
    );

    expect($arrangement->chains[ArrangerOrderService::class]['place']['before'])->toEqual([
        new PluginChainEntry(ArrangerReserveStockPlugin::class, 'acme/checkout', true, placedBy: 'app/store'),
        new PluginChainEntry(ArrangerGiftNotePlugin::class, 'acme/gifts', true),
        new PluginChainEntry(ArrangerLoyaltyPlugin::class, 'acme/gifts', true),
        new PluginChainEntry(ArrangerFraudPlugin::class, 'acme/checkout', true, placedBy: 'app/store'),
    ])->and($arrangement->orderSetBy)->toBe([
        ArrangerOrderService::class => ['place' => ['before' => 'app/store']],
    ]);
});

it('applies the same rules to after plugins', function (): void {
    $arrangement = arrange(
        [
            arrangerModule('app/store', 'app', plugins: [
                ArrangerOrderService::class => [
                    'place' => ['after' => [OtherPlugins::class, ArrangerAuditPlugin::class]],
                ],
            ]),
            arrangerModule('acme/checkout', 'vendor'),
        ],
        [
            'app/store' => [ArrangerMailPlugin::class],
            'acme/checkout' => [ArrangerReceiptPlugin::class, ArrangerAuditPlugin::class],
        ],
    );

    expect($arrangement->chains[ArrangerOrderService::class]['place']['after'] ?? [])->toEqual([
        new PluginChainEntry(ArrangerReceiptPlugin::class, 'acme/checkout', true),
        new PluginChainEntry(ArrangerMailPlugin::class, 'app/store', true),
        new PluginChainEntry(ArrangerAuditPlugin::class, 'acme/checkout', true, placedBy: 'app/store'),
    ]);
});

it('skips a listed plugin that is off and keeps it in the chain as disabled', function (): void {
    $arrangement = arrange(
        [
            arrangerModule('acme/checkout', 'vendor'),
            arrangerModule(
                'app/store',
                'app',
                plugins: [
                    ArrangerOrderService::class => [
                        'place' => ['before' => [ArrangerGiftNotePlugin::class, OtherPlugins::class]],
                    ],
                ],
                disabledPlugins: [ArrangerGiftNotePlugin::class, ArrangerLoyaltyPlugin::class],
            ),
        ],
        [
            'acme/checkout' => [
                ArrangerFraudPlugin::class,
                ArrangerGiftNotePlugin::class,
                ArrangerLoyaltyPlugin::class,
            ],
        ],
    );

    expect($arrangement->chains[ArrangerOrderService::class]['place']['before'])->toEqual([
        new PluginChainEntry(
            ArrangerGiftNotePlugin::class,
            'acme/checkout',
            false,
            placedBy: 'app/store',
            switchedBy: 'app/store',
        ),
        new PluginChainEntry(ArrangerFraudPlugin::class, 'acme/checkout', true),
        new PluginChainEntry(ArrangerLoyaltyPlugin::class, 'acme/checkout', false, switchedBy: 'app/store'),
    ])->and($arrangement->positions(ArrangerOrderService::class, 'place', 'before'))
        ->toBe([ArrangerFraudPlugin::class => 0]);
});

it('runs a plugin that only a replaced list names at the marker of the winning list', function (): void {
    // No marker and a class that does not exist: a replaced list is never checked
    $replaced = [ArrangerReserveStockPlugin::class, 'Acme\\Checkout\\RenamedPlugin'];
    $arrangement = arrange(
        [
            arrangerModule('acme/checkout', 'vendor', plugins: [
                ArrangerOrderService::class => ['place' => ['before' => $replaced]],
            ]),
            arrangerModule('app/store', 'app', plugins: [
                ArrangerOrderService::class => [
                    'place' => ['before' => [ArrangerFraudPlugin::class, OtherPlugins::class]],
                ],
            ]),
        ],
        ['acme/checkout' => [ArrangerReserveStockPlugin::class, ArrangerFraudPlugin::class]],
    );

    expect($arrangement->chains[ArrangerOrderService::class]['place']['before'])->toEqual([
        new PluginChainEntry(ArrangerFraudPlugin::class, 'acme/checkout', true, placedBy: 'app/store'),
        new PluginChainEntry(ArrangerReserveStockPlugin::class, 'acme/checkout', true),
    ])->and($arrangement->replacedLists)->toBe([
        ArrangerOrderService::class => [
            'place' => ['before' => [['module' => 'acme/checkout', 'plugins' => $replaced]]],
        ],
    ]);
});

it(
    'puts the plugins of a replaced class and its replacement in one chain and registers a copy on the replacement',
    function (): void {
        $preferenceRegistry = new PreferenceRegistry();
        $preferenceRegistry->register(ArrangerOrderService::class, ArrangerPriorityOrderService::class);

        $arrangement = arrange(
            [
                arrangerModule('acme/checkout', 'vendor'),
                arrangerModule('app/store', 'app', plugins: [
                    // Under the old class name, naming plugins of both classes
                    ArrangerOrderService::class => [
                        'place' => [
                            'before' => [ArrangerPriorityPlugin::class, OtherPlugins::class, ArrangerFraudPlugin::class],
                        ],
                    ],
                ]),
            ],
            [
                'acme/checkout' => [ArrangerFraudPlugin::class, ArrangerGiftNotePlugin::class],
                'app/store' => [ArrangerPriorityPlugin::class],
            ],
            $preferenceRegistry,
        );

        $gift = new PluginChainEntry(ArrangerGiftNotePlugin::class, 'acme/checkout', true);
        $fraud = new PluginChainEntry(ArrangerFraudPlugin::class, 'acme/checkout', true, placedBy: 'app/store');
        $registered = array_map(
            fn (PluginDefinition $definition): array => [$definition->pluginClass, $definition->targetClass],
            $arrangement->definitions,
        );

        expect($arrangement->chains[ArrangerPriorityOrderService::class]['place']['before'])->toEqual([
            new PluginChainEntry(ArrangerPriorityPlugin::class, 'app/store', true, placedBy: 'app/store'),
            $gift,
            $fraud,
        ])->and($arrangement->chains[ArrangerOrderService::class]['place']['before'])->toEqual([$gift, $fraud])
            ->and($registered)->toBe([
                [ArrangerFraudPlugin::class, ArrangerOrderService::class],
                [ArrangerFraudPlugin::class, ArrangerPriorityOrderService::class],
                [ArrangerGiftNotePlugin::class, ArrangerOrderService::class],
                [ArrangerGiftNotePlugin::class, ArrangerPriorityOrderService::class],
                [ArrangerPriorityPlugin::class, ArrangerPriorityOrderService::class],
            ]);
    },
);

it(
    'turns the before and after hooks of a method off together and drops a definition with no methods left',
    function (): void {
        $preferenceRegistry = new PreferenceRegistry();
        $preferenceRegistry->register(ArrangerOrderService::class, ArrangerPriorityOrderService::class);

        $arrangement = arrange(
            [
                arrangerModule('acme/checkout', 'vendor'),
                arrangerModule('app/store', 'app', plugins: [
                    ArrangerOrderService::class => [
                        'place' => ['disabled' => [ArrangerTrackingPlugin::class, ArrangerTwoMethodPlugin::class]],
                    ],
                ]),
            ],
            ['acme/checkout' => [ArrangerTrackingPlugin::class, ArrangerTwoMethodPlugin::class]],
            $preferenceRegistry,
        );

        $methods = array_map(
            fn (PluginDefinition $definition): array => [
                $definition->pluginClass,
                $definition->targetClass,
                array_keys($definition->beforeMethods),
                array_keys($definition->afterMethods),
            ],
            $arrangement->definitions,
        );

        expect($methods)->toBe([
            [ArrangerTwoMethodPlugin::class, ArrangerOrderService::class, ['cancel'], []],
            [ArrangerTwoMethodPlugin::class, ArrangerPriorityOrderService::class, ['cancel'], []],
        ])->and($arrangement->chains[ArrangerPriorityOrderService::class]['place']['after'])->toEqual([
            new PluginChainEntry(ArrangerTrackingPlugin::class, 'acme/checkout', false, switchedBy: 'app/store'),
        ]);
    },
);

it('refuses an active plugin whose target is replaced by a class that is not a subtype', function (): void {
    $preferenceRegistry = new PreferenceRegistry();
    $preferenceRegistry->register(ArrangerOrderService::class, ArrangerUnrelatedService::class);

    expect(fn () => arrange(
        [arrangerModule('acme/checkout', 'vendor')],
        ['acme/checkout' => [ArrangerFraudPlugin::class]],
        $preferenceRegistry,
    ))->toThrow(PluginException::class, 'does not extend or implement');
});

it('accepts such a replacement when the plugin is off', function (): void {
    $preferenceRegistry = new PreferenceRegistry();
    $preferenceRegistry->register(ArrangerOrderService::class, ArrangerUnrelatedService::class);

    $arrangement = arrange(
        [
            arrangerModule('acme/checkout', 'vendor'),
            arrangerModule('app/store', 'app', disabledPlugins: [ArrangerFraudPlugin::class]),
        ],
        ['acme/checkout' => [ArrangerFraudPlugin::class]],
        $preferenceRegistry,
    );

    expect($arrangement->definitions)->toBeEmpty();
});

it('checks the winning list of a method on which no plugin is left on', function (): void {
    expect(fn () => arrange(
        [
            arrangerModule(
                'app/store',
                'app',
                plugins: [
                    ArrangerOrderService::class => ['place' => ['before' => [ArrangerFraudPlugin::class]]],
                ],
                disabledPlugins: [ArrangerFraudPlugin::class],
            ),
        ],
        ['app/store' => [ArrangerFraudPlugin::class]],
    ))->toThrow(PluginException::class, 'OtherPlugins');
});

it('keeps a definition that never had a before or after method, so the registry still checks it', function (): void {
    $arrangement = arrange(
        [arrangerModule('acme/checkout', 'vendor')],
        ['acme/checkout' => [ArrangerEmptyPlugin::class]],
    );

    expect($arrangement->definitions)->toEqual([
        new PluginDefinition(ArrangerEmptyPlugin::class, ArrangerOrderService::class),
    ]);
});

it('converts to plain arrays and back', function (): void {
    $arrangement = arrange(
        [
            arrangerModule('acme/checkout', 'vendor', plugins: [
                ArrangerOrderService::class => ['place' => ['before' => [OtherPlugins::class]]],
            ]),
            arrangerModule(
                'app/store',
                'app',
                plugins: [
                    ArrangerOrderService::class => [
                        'place' => ['before' => [ArrangerFraudPlugin::class, OtherPlugins::class]],
                    ],
                ],
                disabledPlugins: [ArrangerGiftNotePlugin::class],
            ),
        ],
        ['acme/checkout' => [ArrangerFraudPlugin::class, ArrangerGiftNotePlugin::class]],
    );
    $data = $arrangement->toArray();
    $plain = true;
    array_walk_recursive($data, function (mixed $value) use (&$plain): void {
        $plain = $plain
            && !is_object($value);
    });

    expect($plain)->toBeTrue()
        ->and($arrangement->replacedLists)->not->toBeEmpty()
        ->and(PluginArrangement::fromArray('/tmp/cache.php', $data, $arrangement->definitions))
        ->toEqual($arrangement);
});

it('refuses plain arrays of another shape', function (mixed $data): void {
    expect(fn () => PluginArrangement::fromArray('/tmp/cache.php', $data, []))
        ->toThrow(DiscoveryCacheException::class, "'/tmp/cache.php' is malformed: pluginArrangement");
})->with(function (): array {
    $entry = ['pluginClass' => 'A', 'module' => 'a/b', 'enabled' => true, 'placedBy' => null, 'switchedBy' => null];
    $empty = ['chains' => [], 'orderSetBy' => [], 'replacedLists' => [], 'classLists' => []];
    $data = fn (array $sections): array => [...$empty, ...$sections];
    $at = fn (mixed $leaf): array => ['Target' => ['place' => ['before' => $leaf]]];

    return [
        'no array' => ['chains'],
        'a missing section' => [['chains' => [], 'orderSetBy' => []]],
        'a section that is no array' => [$data(['chains' => 'all'])],
        'a target that is no array' => [$data(['chains' => ['Target' => 'place']])],
        'a method that is no array' => [$data(['chains' => ['Target' => ['place' => 'before']]])],
        'a chain that is no array' => [$data(['chains' => $at('A')])],
        'an entry that is no array' => [$data(['chains' => $at(['A'])])],
        'an entry without a module' => [$data(['chains' => $at([array_diff_key($entry, ['module' => 0])])])],
        'an entry with an unknown key' => [$data(['chains' => $at([[...$entry, 'sortOrder' => 1]])])],
        'a state that is no bool' => [$data(['chains' => $at([[...$entry, 'enabled' => 'yes']])])],
        'a placing module that is no string' => [$data(['chains' => $at([[...$entry, 'placedBy' => 1]])])],
        'an ordering module that is no string' => [$data(['orderSetBy' => $at(['a/b'])])],
        'a replaced list without entries' => [$data(['replacedLists' => $at([['module' => 'a/b']])])],
        'a replaced entry that is no string' => [
            $data(['replacedLists' => $at([['module' => 'a/b', 'plugins' => [1]]])]),
        ],
        'a class list that is no array' => [$data(['classLists' => $at('A')])],
        'a class list entry that is no string' => [$data(['classLists' => $at([1])])],
    ];
});
