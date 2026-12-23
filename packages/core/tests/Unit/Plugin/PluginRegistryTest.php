<?php

declare(strict_types=1);

use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Plugin\OtherPlugins;
use Marko\Core\Plugin\PluginArrangement;
use Marko\Core\Plugin\PluginArranger;
use Marko\Core\Plugin\PluginChainEntry;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginDiscovery;
use Marko\Core\Plugin\PluginRegistry;

// Test fixtures
class OrderService
{
    /** @noinspection PhpUnused - Test fixture */
    public function placeOrder(): string
    {
        return 'order placed';
    }
}

#[Plugin(target: OrderService::class)]
class OrderValidationPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function placeOrder(): void {}
}

#[Plugin(target: OrderService::class)]
class OrderLoggingPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After]
    public function placeOrder(): void {}
}

class PaymentService
{
    /** @noinspection PhpUnused - Test fixture */
    public function processPayment(): string
    {
        return 'payment processed';
    }
}

#[Plugin(target: PaymentService::class)]
class PaymentAuditPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After]
    public function processPayment(): void {}
}

final class FinalTargetService
{
    /** @noinspection PhpUnused - Test fixture */
    public function run(): string
    {
        return 'ran';
    }
}

#[Plugin(target: FinalTargetService::class)]
class FinalTargetServicePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function run(): void {}
}

class FinalMethodTargetService
{
    /** @noinspection PhpUnused - Test fixture */
    final public function locked(): string
    {
        return 'locked';
    }

    /** @noinspection PhpUnused - Test fixture */
    public function open(): string
    {
        return 'open';
    }
}

#[Plugin(target: FinalMethodTargetService::class)]
class FinalMethodTargetServicePlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After]
    public function locked(): void {}
}

it('collects all plugins for a given target class with new definition format', function (): void {
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: OrderValidationPlugin::class,
        targetClass: OrderService::class,
        beforeMethods: ['placeOrder' => ['pluginMethod' => 'placeOrder']],
    ));

    $registry->register(new PluginDefinition(
        pluginClass: OrderLoggingPlugin::class,
        targetClass: OrderService::class,
        afterMethods: ['placeOrder' => ['pluginMethod' => 'placeOrder']],
    ));

    $orderPlugins = $registry->getPluginsFor(OrderService::class);

    $pluginClasses = array_map(fn (PluginDefinition $p) => $p->pluginClass, $orderPlugins);

    expect($orderPlugins)
        ->toBeArray()
        ->toHaveCount(2)
        ->and($pluginClasses)
        ->toContain(OrderValidationPlugin::class)
        ->toContain(OrderLoggingPlugin::class);
});

it('collects all plugins for a given target class', function (): void {
    $registry = new PluginRegistry();

    // Register plugins for OrderService
    $registry->register(new PluginDefinition(
        pluginClass: OrderValidationPlugin::class,
        targetClass: OrderService::class,
        beforeMethods: ['placeOrder' => ['pluginMethod' => 'placeOrder']],
    ));

    $registry->register(new PluginDefinition(
        pluginClass: OrderLoggingPlugin::class,
        targetClass: OrderService::class,
        afterMethods: ['placeOrder' => ['pluginMethod' => 'placeOrder']],
    ));

    // Register plugin for PaymentService
    $registry->register(new PluginDefinition(
        pluginClass: PaymentAuditPlugin::class,
        targetClass: PaymentService::class,
        afterMethods: ['processPayment' => ['pluginMethod' => 'processPayment']],
    ));

    // Get plugins for OrderService
    $orderPlugins = $registry->getPluginsFor(OrderService::class);

    $pluginClasses = array_map(fn (PluginDefinition $p) => $p->pluginClass, $orderPlugins);

    expect($orderPlugins)
        ->toBeArray()
        ->toHaveCount(2)
        ->and($pluginClasses)
        ->toContain(OrderValidationPlugin::class)
        ->toContain(OrderLoggingPlugin::class)
        ->not->toContain(PaymentAuditPlugin::class);
});

// Additional fixtures for sorting test
class SortableService
{
    public function doAction(): void {}
}

#[Plugin(target: SortableService::class)]
class HighPriorityPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function doAction(): void {}
}

#[Plugin(target: SortableService::class)]
class MediumPriorityPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function doAction(): void {}
}

#[Plugin(target: SortableService::class)]
class LowPriorityPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function doAction(): void {}
}

/**
 * An arrangement that runs the given plugins of SortableService::doAction() in the given order.
 *
 * @param list<class-string> $pluginClasses
 */
function pluginRegistryTestArrangement(
    string $timing,
    array $pluginClasses,
): PluginArrangement {
    $chain = array_map(
        fn (string $pluginClass): PluginChainEntry => new PluginChainEntry($pluginClass, 'app/test', true),
        $pluginClasses,
    );

    return new PluginArrangement(chains: [SortableService::class => ['doAction' => [$timing => $chain]]]);
}

// Registers High, Medium and Low, in that order, on SortableService::doAction()
function pluginRegistryTestSortable(
    string $timing,
): PluginRegistry {
    $registry = new PluginRegistry();
    $plugins = [HighPriorityPlugin::class, MediumPriorityPlugin::class, LowPriorityPlugin::class];

    foreach ($plugins as $pluginClass) {
        $methods = ['doAction' => ['pluginMethod' => 'doAction']];
        $registry->register(new PluginDefinition(
            pluginClass: $pluginClass,
            targetClass: SortableService::class,
            beforeMethods: $timing === 'before' ? $methods : [],
            afterMethods: $timing === 'after' ? $methods : [],
        ));
    }

    return $registry;
}

it('returns before plugins in the arranged order', function (): void {
    $registry = pluginRegistryTestSortable('before');
    $order = [MediumPriorityPlugin::class, LowPriorityPlugin::class, HighPriorityPlugin::class];
    $registry->setArrangement(pluginRegistryTestArrangement('before', $order));

    expect(array_column($registry->getBeforeMethodsFor(SortableService::class, 'doAction'), 'pluginClass'))
        ->toBe($order);
});

it('returns after plugins in the arranged order', function (): void {
    $registry = pluginRegistryTestSortable('after');
    $order = [MediumPriorityPlugin::class, LowPriorityPlugin::class, HighPriorityPlugin::class];
    $registry->setArrangement(pluginRegistryTestArrangement('after', $order));

    expect(array_column($registry->getAfterMethodsFor(SortableService::class, 'doAction'), 'pluginClass'))
        ->toBe($order);
});

it('runs a plugin the arrangement does not mention after the arranged ones, in registration order', function (): void {
    $registry = pluginRegistryTestSortable('before');
    $registry->setArrangement(pluginRegistryTestArrangement('before', [LowPriorityPlugin::class]));

    expect(array_column($registry->getBeforeMethodsFor(SortableService::class, 'doAction'), 'pluginClass'))
        ->toBe([LowPriorityPlugin::class, HighPriorityPlugin::class, MediumPriorityPlugin::class]);
});

it('returns plugins in registration order without an arrangement', function (): void {
    $registry = new PluginRegistry();

    // Neither the class names nor the declaration order give this order
    foreach ([LowPriorityPlugin::class, HighPriorityPlugin::class] as $pluginClass) {
        $registry->register(new PluginDefinition(
            pluginClass: $pluginClass,
            targetClass: SortableService::class,
            beforeMethods: ['doAction' => ['pluginMethod' => 'doAction']],
        ));
    }

    expect(array_column($registry->getBeforeMethodsFor(SortableService::class, 'doAction'), 'pluginClass'))
        ->toBe([LowPriorityPlugin::class, HighPriorityPlugin::class]);
});

it('keeps several methods of one plugin class in registration order', function (): void {
    $registry = pluginRegistryTestSortable('before');
    $registry->register(new PluginDefinition(
        pluginClass: LowPriorityPlugin::class,
        targetClass: SortableService::class,
        beforeMethods: ['doAction' => ['pluginMethod' => 'again']],
    ));
    $registry->setArrangement(pluginRegistryTestArrangement('before', [LowPriorityPlugin::class]));

    expect(array_column($registry->getBeforeMethodsFor(SortableService::class, 'doAction'), 'method'))
        ->toBe(['doAction', 'again', 'doAction', 'doAction']);
});

it('accepts two plugins on the same method and timing', function (string $timing): void {
    $registry = new PluginRegistry();

    foreach ([ConflictPluginA::class, ConflictPluginB::class] as $pluginClass) {
        $methods = ['save' => ['pluginMethod' => 'save']];
        $registry->register(new PluginDefinition(
            pluginClass: $pluginClass,
            targetClass: ConflictTargetService::class,
            beforeMethods: $timing === 'before' ? $methods : [],
            afterMethods: $timing === 'after' ? $methods : [],
        ));
    }

    $plugins = $timing === 'before'
        ? $registry->getBeforeMethodsFor(ConflictTargetService::class, 'save')
        : $registry->getAfterMethodsFor(ConflictTargetService::class, 'save');

    expect(array_column($plugins, 'pluginClass'))->toBe([ConflictPluginA::class, ConflictPluginB::class]);
})->with(['before', 'after']);

class ReplacedShippingService
{
    public function ship(): void {}
}

class ReplacementShippingService extends ReplacedShippingService {}

#[Plugin(target: ReplacedShippingService::class)]
class ReplacedShippingPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function ship(): void {}
}

#[Plugin(target: ReplacementShippingService::class)]
class ReplacementShippingPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function ship(): void {}
}

it('runs the plugins of a replaced class and its replacement in the arranged order', function (): void {
    $preferenceRegistry = new PreferenceRegistry();
    $preferenceRegistry->register(ReplacedShippingService::class, ReplacementShippingService::class);
    $discovery = new PluginDiscovery();
    // Without the list, the vendor plugin on the replaced class would run first
    $order = [ReplacementShippingPlugin::class, ReplacedShippingPlugin::class];
    $arrangement = new PluginArranger()->arrange(
        [
            new ModuleManifest(name: 'acme/shipping', version: '1.0.0', source: 'vendor'),
            new ModuleManifest(name: 'app/store', version: '1.0.0', source: 'app', plugins: [
                ReplacedShippingService::class => ['ship' => ['before' => [...$order, OtherPlugins::class]]],
            ]),
        ],
        [
            'acme/shipping' => [$discovery->parsePluginClass(ReplacedShippingPlugin::class)],
            'app/store' => [$discovery->parsePluginClass(ReplacementShippingPlugin::class)],
        ],
        $preferenceRegistry,
    );

    $registry = new PluginRegistry();
    array_map($registry->register(...), $arrangement->definitions);
    $registry->setArrangement($arrangement);
    $classesFor = fn (string $target): array => array_column(
        $registry->getBeforeMethodsFor($target, 'ship'),
        'pluginClass',
    );

    expect($classesFor(ReplacementShippingService::class))->toBe($order)
        ->and($classesFor(ReplacedShippingService::class))->toBe([ReplacedShippingPlugin::class]);
});

// Fixtures for new target-method-keyed registry tests
class InvoiceService
{
    public function create(): void {}

    public function cancel(): void {}
}

#[Plugin(target: InvoiceService::class)]
class InvoiceValidationPlugin
{
    /** @noinspection PhpUnused */
    #[Before]
    public function create(): void {}
}

#[Plugin(target: InvoiceService::class)]
class InvoiceAuditPlugin
{
    /** @noinspection PhpUnused */
    #[After]
    public function cancel(): void {}
}

#[Plugin(target: InvoiceService::class)]
class InvoiceNotifyPlugin
{
    /** @noinspection PhpUnused */
    #[After(method: 'create')]
    public function notifyCreate(): void {}
}

it('matches before plugins by target method name directly', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceValidationPlugin::class,
        targetClass: InvoiceService::class,
        beforeMethods: ['create' => ['pluginMethod' => 'create']],
    ));

    $result = $registry->getBeforeMethodsFor(InvoiceService::class, 'create');

    expect($result)->toHaveCount(1)
        ->and($result[0]['pluginClass'])->toBe(InvoiceValidationPlugin::class)
        ->and($result[0]['method'])->toBe('create');
});

it('matches after plugins by target method name directly', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceAuditPlugin::class,
        targetClass: InvoiceService::class,
        afterMethods: ['cancel' => ['pluginMethod' => 'cancel']],
    ));

    $result = $registry->getAfterMethodsFor(InvoiceService::class, 'cancel');

    expect($result)->toHaveCount(1)
        ->and($result[0]['pluginClass'])->toBe(InvoiceAuditPlugin::class)
        ->and($result[0]['method'])->toBe('cancel');
});

it('returns plugin method name in result for invocation', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceValidationPlugin::class,
        targetClass: InvoiceService::class,
        beforeMethods: ['create' => ['pluginMethod' => 'create']],
    ));

    $result = $registry->getBeforeMethodsFor(InvoiceService::class, 'create');

    expect($result[0])->toHaveKey('method')
        ->and($result[0]['method'])->toBe('create');
});

it('returns correct plugin method name when method param differs from target', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceNotifyPlugin::class,
        targetClass: InvoiceService::class,
        afterMethods: ['create' => ['pluginMethod' => 'notifyCreate']],
    ));

    $result = $registry->getAfterMethodsFor(InvoiceService::class, 'create');

    expect($result)->toHaveCount(1)
        ->and($result[0]['method'])->toBe('notifyCreate')
        ->and($result[0]['pluginClass'])->toBe(InvoiceNotifyPlugin::class);
});

it('returns empty array when no plugins match target method', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceValidationPlugin::class,
        targetClass: InvoiceService::class,
        beforeMethods: ['create' => ['pluginMethod' => 'create']],
    ));

    $result = $registry->getBeforeMethodsFor(InvoiceService::class, 'cancel');

    expect($result)->toBeArray()->toBeEmpty();
});

it('returns the subject flag with each before method', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceValidationPlugin::class,
        targetClass: InvoiceService::class,
        beforeMethods: ['create' => ['pluginMethod' => 'create', 'subject' => true]],
    ));

    $result = $registry->getBeforeMethodsFor(InvoiceService::class, 'create');

    expect($result)->toHaveCount(1)
        ->and($result[0]['subject'])->toBeTrue();
});

it('returns the subject flag with each after method', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceAuditPlugin::class,
        targetClass: InvoiceService::class,
        afterMethods: ['cancel' => ['pluginMethod' => 'cancel', 'subject' => true]],
    ));

    $result = $registry->getAfterMethodsFor(InvoiceService::class, 'cancel');

    expect($result)->toHaveCount(1)
        ->and($result[0]['subject'])->toBeTrue();
});

it('returns a false subject flag for a plugin definition entry without the subject key', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceValidationPlugin::class,
        targetClass: InvoiceService::class,
        beforeMethods: ['create' => ['pluginMethod' => 'create']],
    ));
    $registry->register(new PluginDefinition(
        pluginClass: InvoiceAuditPlugin::class,
        targetClass: InvoiceService::class,
        afterMethods: ['cancel' => ['pluginMethod' => 'cancel']],
    ));

    $before = $registry->getBeforeMethodsFor(InvoiceService::class, 'create');
    $after = $registry->getAfterMethodsFor(InvoiceService::class, 'cancel');

    expect($before[0]['subject'])->toBeFalse()
        ->and($after[0]['subject'])->toBeFalse();
});

// Fixtures for two plugins on one method

class ConflictTargetService
{
    public function save(): void {}
}

#[Plugin(target: ConflictTargetService::class)]
class ConflictPluginA
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function save(): void {}
}

#[Plugin(target: ConflictTargetService::class)]
class ConflictPluginB
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function save(): void {}
}

// Fixtures for plugin-targeting-plugin tests
class TargetBusinessService
{
    public function execute(): void {}
}

#[Plugin(target: TargetBusinessService::class)]
class PluginThatIsTargeted
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function execute(): void {}
}

#[Plugin(target: PluginThatIsTargeted::class)]
class PluginTargetingPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function execute(): void {}
}

it('throws PluginException when registering a plugin that targets another plugin class', function (): void {
    $registry = new PluginRegistry();

    expect(fn () => $registry->register(new PluginDefinition(
        pluginClass: PluginTargetingPlugin::class,
        targetClass: PluginThatIsTargeted::class,
        beforeMethods: ['execute' => ['pluginMethod' => 'execute']],
    )))->toThrow(PluginException::class);
});

it('includes helpful message suggesting Preference as alternative', function (): void {
    $registry = new PluginRegistry();

    try {
        $registry->register(new PluginDefinition(
            pluginClass: PluginTargetingPlugin::class,
            targetClass: PluginThatIsTargeted::class,
            beforeMethods: ['execute' => ['pluginMethod' => 'execute']],
        ));
        expect(false)->toBeTrue('Expected PluginException to be thrown');
    } catch (PluginException $e) {
        expect($e->getMessage())->toContain('PluginThatIsTargeted')
            ->and($e->getSuggestion())->toContain('Preference');
    }
});

it('allows registering plugins that target non-plugin classes', function (): void {
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: PluginThatIsTargeted::class,
        targetClass: TargetBusinessService::class,
        beforeMethods: ['execute' => ['pluginMethod' => 'execute']],
    ));

    expect($registry->getPluginsFor(TargetBusinessService::class))->toHaveCount(1);
});

// New test fixtures for interface-aware lookup tests
interface RegistryLookupInterfaceA
{
    public function doSomething(): void;
}

interface RegistryLookupInterfaceB
{
    public function doSomething(): void;
}

class RegistryLookupClassDirect
{
    /** @noinspection PhpUnused - Test fixture */
    public function doSomething(): void {}
}

class RegistryLookupClassViaInterface implements RegistryLookupInterfaceA
{
    public function doSomething(): void {}
}

class RegistryLookupClassTwoInterfaces implements RegistryLookupInterfaceA, RegistryLookupInterfaceB
{
    public function doSomething(): void {}
}

class RegistryLookupClassNoPlugins {}

#[Plugin(target: RegistryLookupClassDirect::class)]
class RegistryLookupDirectPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function doSomething(): void {}
}

#[Plugin(target: RegistryLookupInterfaceA::class)]
class RegistryLookupInterfaceAPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function doSomething(): void {}
}

#[Plugin(target: RegistryLookupInterfaceB::class)]
class RegistryLookupInterfaceBPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function doSomething(): void {}
}

#[Plugin(target: RegistryLookupClassViaInterface::class)]
class RegistryLookupViaInterfaceClassPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before]
    public function doSomething(): void {}
}

it('finds plugins when checking class that directly has plugins registered', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupDirectPlugin::class,
        targetClass: RegistryLookupClassDirect::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));

    expect($registry->hasPluginsForClassOrInterfaces(RegistryLookupClassDirect::class))->toBeTrue();
});

it('finds plugins when checking class whose interface has plugins registered', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupInterfaceAPlugin::class,
        targetClass: RegistryLookupInterfaceA::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));

    expect($registry->hasPluginsForClassOrInterfaces(RegistryLookupClassViaInterface::class))->toBeTrue();
});

it('returns false when class and none of its interfaces have plugins', function (): void {
    $registry = new PluginRegistry();

    expect($registry->hasPluginsForClassOrInterfaces(RegistryLookupClassNoPlugins::class))->toBeFalse();
});

it('returns the direct class as effective target when class itself has plugins', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupDirectPlugin::class,
        targetClass: RegistryLookupClassDirect::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));

    expect($registry->getEffectiveTargetClass(RegistryLookupClassDirect::class))
        ->toBe(RegistryLookupClassDirect::class);
});

it('returns the interface as effective target when only the interface has plugins', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupInterfaceAPlugin::class,
        targetClass: RegistryLookupInterfaceA::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));

    expect($registry->getEffectiveTargetClass(RegistryLookupClassViaInterface::class))
        ->toBe(RegistryLookupInterfaceA::class);
});

it('prefers class-level plugins over interface-level plugins when both exist', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupInterfaceAPlugin::class,
        targetClass: RegistryLookupInterfaceA::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupViaInterfaceClassPlugin::class,
        targetClass: RegistryLookupClassViaInterface::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));

    expect($registry->getEffectiveTargetClass(RegistryLookupClassViaInterface::class))
        ->toBe(RegistryLookupClassViaInterface::class);
});

it('checks all implemented interfaces not just the first one', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupInterfaceBPlugin::class,
        targetClass: RegistryLookupInterfaceB::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));

    // RegistryLookupClassTwoInterfaces implements both A and B, but only B has a plugin
    expect($registry->getEffectiveTargetClass(RegistryLookupClassTwoInterfaces::class))
        ->toBe(RegistryLookupInterfaceB::class);
});

it('throws PluginException when multiple interfaces of a class have plugins registered', function (): void {
    $registry = new PluginRegistry();
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupInterfaceAPlugin::class,
        targetClass: RegistryLookupInterfaceA::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));
    $registry->register(new PluginDefinition(
        pluginClass: RegistryLookupInterfaceBPlugin::class,
        targetClass: RegistryLookupInterfaceB::class,
        beforeMethods: ['doSomething' => ['pluginMethod' => 'doSomething']],
    ));

    // RegistryLookupClassTwoInterfaces implements both A and B, both have plugins
    expect(fn () => $registry->getEffectiveTargetClass(RegistryLookupClassTwoInterfaces::class))
        ->toThrow(PluginException::class);
});

it('refuses a plugin that targets a final class', function (): void {
    $registry = new PluginRegistry();

    expect(fn () => $registry->register(new PluginDefinition(
        pluginClass: FinalTargetServicePlugin::class,
        targetClass: FinalTargetService::class,
        beforeMethods: ['run' => ['pluginMethod' => 'run']],
    )))->toThrow(
        PluginException::class,
        "Plugin 'FinalTargetServicePlugin' cannot target 'FinalTargetService' because 'FinalTargetService' is a final class",
    );
});

it('refuses a plugin hook on a final method of the target class', function (): void {
    $registry = new PluginRegistry();

    expect(fn () => $registry->register(new PluginDefinition(
        pluginClass: FinalMethodTargetServicePlugin::class,
        targetClass: FinalMethodTargetService::class,
        afterMethods: ['locked' => ['pluginMethod' => 'locked']],
    )))->toThrow(
        PluginException::class,
        "Plugin 'FinalMethodTargetServicePlugin' cannot hook 'FinalMethodTargetService::locked()' because the method is final",
    );
});

it('accepts a plugin on a non-final method of a class that has other final methods', function (): void {
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: FinalMethodTargetServicePlugin::class,
        targetClass: FinalMethodTargetService::class,
        beforeMethods: ['open' => ['pluginMethod' => 'locked']],
    ));

    expect($registry->hasPluginsFor(FinalMethodTargetService::class))->toBeTrue();
});

// ---------------------------------------------------------------------------
// By-reference methods
// ---------------------------------------------------------------------------

interface ReferenceHookTargetInterface
{
    public function collect(array &$items): void;

    public function &items(): array;
}

class ReferenceHookTargetService implements ReferenceHookTargetInterface
{
    private array $items = [];

    public function collect(
        array &$items,
    ): void {
        $items[] = 'collected';
    }

    public function &items(): array
    {
        return $this->items;
    }
}

class ReferenceHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function collect(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function items(): void {}
}

it('throws when a plugin hooks a method with a by-reference parameter', function (
    string $targetClass,
    string $timing,
): void {
    $registry = new PluginRegistry();

    expect(fn () => $registry->register(new PluginDefinition(
        pluginClass: ReferenceHookPlugin::class,
        targetClass: $targetClass,
        beforeMethods: $timing === 'before' ? ['collect' => ['pluginMethod' => 'collect']] : [],
        afterMethods: $timing === 'after' ? ['collect' => ['pluginMethod' => 'collect']] : [],
    )))->toThrow(
        PluginException::class,
        "Plugin 'ReferenceHookPlugin' cannot hook '$targetClass::collect()' because its parameter '\$items' is passed by reference",
    );
})->with([
    'interface, before' => [ReferenceHookTargetInterface::class, 'before'],
    'interface, after' => [ReferenceHookTargetInterface::class, 'after'],
    'class, before' => [ReferenceHookTargetService::class, 'before'],
    'class, after' => [ReferenceHookTargetService::class, 'after'],
]);

it('throws when a plugin hooks a method that returns by reference', function (): void {
    $registry = new PluginRegistry();

    expect(fn () => $registry->register(new PluginDefinition(
        pluginClass: ReferenceHookPlugin::class,
        targetClass: ReferenceHookTargetInterface::class,
        afterMethods: ['items' => ['pluginMethod' => 'items']],
    )))->toThrow(
        PluginException::class,
        "Plugin 'ReferenceHookPlugin' cannot hook 'ReferenceHookTargetInterface::items()' because the method returns by reference",
    );
});

// ---------------------------------------------------------------------------
// Hooks on methods the target does not have
// ---------------------------------------------------------------------------

interface MissingHookTargetInterface
{
    public function saveOrder(): void;

    public function cancelOrder(): void;
}

class MissingHookTargetClass
{
    /** @noinspection PhpUnused - Test fixture */
    public function saveOrder(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function cancelOrder(): void {}

    // Closer to the hooked name than saveOrder(), but the interceptor never wraps it
    /** @noinspection PhpUnused - Test fixture */
    private function saveOrdr(): void {}
}

class MissingHookTargetMagicClass
{
    /** @noinspection PhpUnused - Test fixture */
    public function saveOrder(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function cancelOrder(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function __call(
        string $name,
        array $arguments,
    ): null {
        return null;
    }
}

class MissingHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function saveOrdre(): void {}
}

// Registers the plugin in a new registry; returns the exception that refuses it, or null when it is accepted
function pluginRegistryTestRefusal(
    PluginDefinition $plugin,
): ?PluginException {
    try {
        new PluginRegistry()->register($plugin);
    } catch (PluginException $exception) {
        return $exception;
    }

    return null;
}

class TypoHookTarget
{
    /** @noinspection PhpUnused - Test fixture */
    public function index(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function show(): void {}
}

class TypoHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function indx(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function idnex(): void {}
}

// Registers a plugin that hooks one name with the given attribute; returns the exception that refuses it
function pluginRegistryTestHookRefusal(
    string $pluginClass,
    string $targetClass,
    string $hook,
    string $hooked,
    ?string $pluginMethod = null,
): ?PluginException {
    $entry = [$hooked => ['pluginMethod' => $pluginMethod ?? $hooked]];

    return pluginRegistryTestRefusal(new PluginDefinition(
        pluginClass: $pluginClass,
        targetClass: $targetClass,
        beforeMethods: $hook === 'Before' ? $entry : [],
        afterMethods: $hook === 'After' ? $entry : [],
    ));
}

it('suggests only the closest method for a typo in a hook', function (
    string $pluginClass,
    string $targetClass,
    string $hook,
    string $hooked,
    string $closest,
): void {
    $thrown = pluginRegistryTestHookRefusal($pluginClass, $targetClass, $hook, $hooked);

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getSuggestion())
        ->toBe("Did you mean $closest()? Rename the plugin method, or use #[$hook(method: '$closest')]");
})->with([
    'indx with After' => [TypoHookPlugin::class, TypoHookTarget::class, 'After', 'indx', 'index'],
    'indx with Before' => [TypoHookPlugin::class, TypoHookTarget::class, 'Before', 'indx', 'index'],
    'idnex' => [TypoHookPlugin::class, TypoHookTarget::class, 'After', 'idnex', 'index'],
    'saveOrdre on a class' => [MissingHookPlugin::class, MissingHookTargetClass::class, 'Before', 'saveOrdre', 'saveOrder'],
    'saveOrdre on an interface' => [MissingHookPlugin::class, MissingHookTargetInterface::class, 'Before', 'saveOrdre', 'saveOrder'],
    'saveOrdre on a class with __call()' => [MissingHookPlugin::class, MissingHookTargetMagicClass::class, 'Before', 'saveOrdre', 'saveOrder'],
    'a name that differs only in case' => [CaseHookPlugin::class, CaseHookTarget::class, 'Before', 'Save', 'save'],
]);

class ExplicitHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before(method: 'indx')]
    public function beforeIndex(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    #[After(method: 'indx')]
    public function afterIndex(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    #[Before(method: 'indx')]
    public function indx(): void {}
}

class ExplicitSameNameAfterHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    #[After(method: 'indx')]
    public function indx(): void {}
}

it('says only to correct the method value when the hook sets it', function (
    string $pluginClass,
    string $hook,
    string $pluginMethod,
): void {
    $thrown = pluginRegistryTestHookRefusal($pluginClass, TypoHookTarget::class, $hook, 'indx', $pluginMethod);

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getSuggestion())
        ->toBe("Did you mean index()? Correct it to method: 'index'");
})->with([
    'another name with Before' => [ExplicitHookPlugin::class, 'Before', 'beforeIndex'],
    'another name with After' => [ExplicitHookPlugin::class, 'After', 'afterIndex'],
    'the same name with Before' => [ExplicitHookPlugin::class, 'Before', 'indx'],
    'the same name with After' => [ExplicitSameNameAfterHookPlugin::class, 'After', 'indx'],
]);

class FarHookTarget
{
    /** @noinspection PhpUnused - Test fixture */
    public function set(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function cacheKey(): void {}
}

class FarHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function get(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function renderInvoice(): void {}
}

it('gives the longer advice when no method has a similar name', function (string $hooked): void {
    $thrown = pluginRegistryTestHookRefusal(FarHookPlugin::class, FarHookTarget::class, 'After', $hooked);

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getSuggestion())
        ->toBe(
            "If $hooked() was removed or became a property, delete the hook: plugins intercept methods, not properties. To change the class itself, use a Preference. If only a subclass or an implementation declares $hooked(), target that class",
        );
})->with([
    'an unrelated name' => ['renderInvoice'],
    'get where only set exists' => ['get'],
]);

class LeftoverPrefixHookTarget
{
    /** @noinspection PhpUnused - Test fixture */
    public function save(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function getPost(): void {}

    // One edit from the hooked name beforeSave, but the leftover prefix still names save()
    /** @noinspection PhpUnused - Test fixture */
    public function beforeSav(): void {}
}

class LeftoverPrefixHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function beforeSave(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function afterSave(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function afterGetPost(): void {}
}

it('suggests the method behind a leftover before or after prefix', function (
    string $hook,
    string $hooked,
    string $closest,
): void {
    $thrown = pluginRegistryTestHookRefusal(
        LeftoverPrefixHookPlugin::class,
        LeftoverPrefixHookTarget::class,
        $hook,
        $hooked,
    );

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getSuggestion())
        ->toBe("Did you mean $closest()? Rename the plugin method, or use #[$hook(method: '$closest')]");
})->with([
    'beforeSave with Before' => ['Before', 'beforeSave', 'save'],
    'afterSave with After' => ['After', 'afterSave', 'save'],
    'afterGetPost' => ['After', 'afterGetPost', 'getPost'],
]);

class AccessorPrefixHookTarget
{
    /** @noinspection PhpUnused - Test fixture */
    public function setName(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function hasActive(): void {}
}

class AccessorPrefixHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function getName(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function isActive(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function getNme(): void {}
}

it('gives the longer advice for a different accessor prefix', function (string $hooked): void {
    $thrown = pluginRegistryTestHookRefusal(
        AccessorPrefixHookPlugin::class,
        AccessorPrefixHookTarget::class,
        'After',
        $hooked,
    );

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getSuggestion())
        ->toBe(
            "If $hooked() was removed or became a property, delete the hook: plugins intercept methods, not properties. To change the class itself, use a Preference. If only a subclass or an implementation declares $hooked(), target that class",
        );
})->with([
    'getName for setName' => ['getName'],
    'isActive for hasActive' => ['isActive'],
    'getNme for setName' => ['getNme'],
]);

class PrefixLikeWordHookTarget
{
    /** @noinspection PhpUnused - Test fixture */
    public function issue(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function settle(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public function getName(): void {}
}

class PrefixLikeWordHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function issu(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function settel(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function getNmae(): void {}
}

it('keeps a close match for words that only start like a prefix', function (
    string $hooked,
    string $closest,
): void {
    $thrown = pluginRegistryTestHookRefusal(
        PrefixLikeWordHookPlugin::class,
        PrefixLikeWordHookTarget::class,
        'After',
        $hooked,
    );

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getSuggestion())
        ->toBe("Did you mean $closest()? Rename the plugin method, or use #[After(method: '$closest')]");
})->with([
    'issu for issue' => ['issu', 'issue'],
    'settel for settle' => ['settel', 'settle'],
]);

it('keeps a close match when both names have the same accessor prefix', function (): void {
    $thrown = pluginRegistryTestHookRefusal(
        PrefixLikeWordHookPlugin::class,
        PrefixLikeWordHookTarget::class,
        'After',
        'getNmae',
    );

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getSuggestion())
        ->toBe("Did you mean getName()? Rename the plugin method, or use #[After(method: 'getName')]");
});

class PropertyAndMethodHookTarget
{
    /** @noinspection PhpUnused - Test fixture */
    public int $maxAge = 60;

    /** @noinspection PhpUnused - Test fixture */
    public function maxAges(): int
    {
        return 60;
    }
}

it('keeps the property advice when a method has a similar name', function (): void {
    $thrown = pluginRegistryTestHookRefusal(
        PropertyHookPlugin::class,
        PropertyAndMethodHookTarget::class,
        'After',
        'maxAge',
    );

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getSuggestion())
        ->toBe(
            "The closest method of 'PropertyAndMethodHookTarget' that can be hooked is maxAges(). If maxAge() was removed or became a property, delete the hook: plugins intercept methods, not properties. To change the class itself, replace it with a Preference. A method that only a subclass or an implementation declares needs that class as the plugin target",
        );
});

class PropertyHookTarget
{
    /** @noinspection PhpUnused - Test fixture */
    public int $maxAge = 60;

    /** @noinspection PhpUnused - Test fixture */
    public function cacheKey(): string
    {
        return 'key';
    }
}

class PropertyHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function maxAge(): void {}

    /** @noinspection PhpUnused - Invoked via reflection */
    public function getMaxAge(): void {}
}

it('says that a hooked getter became a property', function (string $hooked): void {
    $thrown = pluginRegistryTestRefusal(new PluginDefinition(
        pluginClass: PropertyHookPlugin::class,
        targetClass: PropertyHookTarget::class,
        afterMethods: [$hooked => ['pluginMethod' => $hooked]],
    ));

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getMessage())
        ->toContain("'PropertyHookTarget::\$maxAge' is a property now");
})->with([
    'the property name' => ['maxAge'],
    'the getter name' => ['getMaxAge'],
]);

class CaseHookTarget
{
    /** @noinspection PhpUnused - Test fixture */
    public function save(): void {}
}

class CaseHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function Save(): void {}
}

it('refuses a hook whose name differs from the method only in case', function (): void {
    $thrown = pluginRegistryTestRefusal(new PluginDefinition(
        pluginClass: CaseHookPlugin::class,
        targetClass: CaseHookTarget::class,
        beforeMethods: ['Save' => ['pluginMethod' => 'Save']],
    ));

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getMessage())
        ->toContain("'CaseHookTarget::Save()'");
});

interface ParentHookInterface
{
    public function parentOperation(): void;
}

interface ChildHookInterface extends ParentHookInterface {}

abstract class HookBase
{
    /** @noinspection PhpUnused - Test fixture */
    public function inherited(): void {}

    abstract public function declaredAbstract(): void;
}

class NotWrappedHookTarget extends HookBase implements ChildHookInterface
{
    public function __construct() {}

    public function declaredAbstract(): void {}

    public function parentOperation(): void {}

    /** @noinspection PhpUnused - Test fixture */
    public static function build(): void {}

    /** @noinspection PhpUnused - Test fixture */
    protected function guarded(): void {}

    /** @noinspection PhpUnused - Test fixture */
    private function hidden(): void {}
}

class NotWrappedHookPlugin
{
    /** @noinspection PhpUnused - Invoked via reflection */
    public function guarded(): void {}
}

it('refuses a hook on a method the interceptor never wraps', function (
    string $method,
    string $reason,
): void {
    $thrown = pluginRegistryTestRefusal(new PluginDefinition(
        pluginClass: NotWrappedHookPlugin::class,
        targetClass: NotWrappedHookTarget::class,
        afterMethods: [$method => ['pluginMethod' => 'guarded']],
    ));

    expect($thrown)->toBeInstanceOf(PluginException::class)
        ->and($thrown->getMessage())
        ->toContain("hooks 'NotWrappedHookTarget::$method()' with #[After]")
        ->toContain("$method() is $reason")
        ->and($thrown->getSuggestion())
        ->toContain('public method')
        ->toContain('Preference');
})->with([
    'protected' => ['guarded', 'protected'],
    'private' => ['hidden', 'private'],
    'static' => ['build', 'static'],
    'constructor' => ['__construct', 'the constructor'],
]);

it('accepts a hook on an inherited public method and on a method of a parent interface', function (
    string $method,
): void {
    $registry = new PluginRegistry();

    $registry->register(new PluginDefinition(
        pluginClass: NotWrappedHookPlugin::class,
        targetClass: NotWrappedHookTarget::class,
        afterMethods: [$method => ['pluginMethod' => 'guarded']],
    ));

    expect($registry->hasPluginsFor(NotWrappedHookTarget::class))->toBeTrue();
})->with([
    'an inherited public method' => ['inherited'],
    'an abstract method of the parent class' => ['declaredAbstract'],
    'a method of a parent interface' => ['parentOperation'],
]);
