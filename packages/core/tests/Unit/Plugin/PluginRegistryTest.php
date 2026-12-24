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

    $pluginClasses = array_map(fn (PluginDefinition $p): string => $p->pluginClass, $orderPlugins);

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

    $pluginClasses = array_map(fn (PluginDefinition $p): string => $p->pluginClass, $orderPlugins);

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

// Fixtures for the targets of an object
interface TargetsStorageInterface
{
    public function save(): void;

    public function find(): void;
}

interface TargetsCachedStorageInterface extends TargetsStorageInterface {}

interface TargetsIndexInterface
{
    // Spelled unlike save() on purpose: PHP compares method names without case
    public function Save(): void;
}

class TargetsBaseRepository
{
    public function save(): void {}
}

class TargetsRepository extends TargetsBaseRepository implements TargetsCachedStorageInterface, TargetsIndexInterface
{
    /** @noinspection PhpUnused - Test fixture */
    public function find(): void {}
}

class TargetsUnpluggedRepository extends TargetsRepository {}

class TargetsStoragePlugin {}

class TargetsCachedStoragePlugin {}

class TargetsIndexPlugin {}

class TargetsBasePlugin {}

class TargetsRepositoryPlugin {}

/**
 * A plugin of one target, with its method run() before each given method.
 *
 * @param class-string $pluginClass
 * @param class-string $targetClass
 */
function targetsPlugin(
    string $pluginClass,
    string $targetClass,
    string ...$methods,
): PluginDefinition {
    return new PluginDefinition(
        pluginClass: $pluginClass,
        targetClass: $targetClass,
        beforeMethods: array_fill_keys($methods, ['pluginMethod' => 'run']),
    );
}

function targetsRegistry(
    PluginDefinition ...$plugins,
): PluginRegistry {
    $registry = new PluginRegistry();

    foreach ($plugins as $plugin) {
        $registry->register($plugin);
    }

    return $registry;
}

it('lists every plugged interface and class of an object, interfaces first', function (): void {
    $registry = targetsRegistry(
        targetsPlugin(TargetsRepositoryPlugin::class, TargetsRepository::class, 'save'),
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
        targetsPlugin(TargetsIndexPlugin::class, TargetsIndexInterface::class, 'Save'),
    );

    expect($registry->getPluginTargets(TargetsRepository::class))->toBe([
        TargetsStorageInterface::class,
        TargetsIndexInterface::class,
        TargetsRepository::class,
    ]);
});

it('puts a parent interface before an interface that extends it', function (): void {
    $registry = targetsRegistry(
        targetsPlugin(TargetsCachedStoragePlugin::class, TargetsCachedStorageInterface::class, 'save'),
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
    );

    expect($registry->getPluginTargets(TargetsRepository::class))->toBe([
        TargetsStorageInterface::class,
        TargetsCachedStorageInterface::class,
    ]);
});

it('puts the bound class before the real class of the object', function (): void {
    $registry = targetsRegistry(
        targetsPlugin(TargetsRepositoryPlugin::class, TargetsRepository::class, 'save'),
        targetsPlugin(TargetsBasePlugin::class, TargetsBaseRepository::class, 'save'),
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
    );

    expect($registry->getPluginTargets(TargetsRepository::class, [TargetsBaseRepository::class]))->toBe([
        TargetsStorageInterface::class,
        TargetsBaseRepository::class,
        TargetsRepository::class,
    ])
        ->and($registry->getPluginTargets(TargetsRepository::class, [TargetsRepository::class]))->toBe([
            TargetsStorageInterface::class,
            TargetsRepository::class,
        ])
        // The real class is last, also when it is named before another bound class
        ->and($registry->getPluginTargets(
            TargetsRepository::class,
            [TargetsRepository::class, TargetsBaseRepository::class],
        ))->toBe([
            TargetsStorageInterface::class,
            TargetsBaseRepository::class,
            TargetsRepository::class,
        ]);
});

interface TargetsUnrelatedInterface
{
    public function save(): void;
}

class TargetsUnrelatedPlugin {}

it('lists no target for a bound name that is an interface or no class', function (): void {
    $registry = targetsRegistry(
        targetsPlugin(TargetsUnrelatedPlugin::class, TargetsUnrelatedInterface::class, 'save'),
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
    );

    expect($registry->getPluginTargets(
        TargetsRepository::class,
        [TargetsUnrelatedInterface::class, 'prices', TargetsBaseRepository::class],
    ))->toBe([TargetsStorageInterface::class])
        // A plugin on a parent class gives no target, unless the object is bound under that class
        ->and(targetsRegistry(
            targetsPlugin(TargetsRepositoryPlugin::class, TargetsRepository::class, 'save'),
        )->getPluginTargets(TargetsUnpluggedRepository::class))->toBeEmpty();
});

it('gives the methods of all targets for one hooked method, each target in its own order', function (): void {
    $registry = targetsRegistry(
        targetsPlugin(TargetsRepositoryPlugin::class, TargetsRepository::class, 'save'),
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
        targetsPlugin(TargetsBasePlugin::class, TargetsStorageInterface::class, 'save'),
    );
    // The list of the interface puts the plugin registered last first
    $registry->setArrangement(new PluginArrangement(chains: [
        TargetsStorageInterface::class => ['save' => ['before' => [
            new PluginChainEntry(TargetsBasePlugin::class, 'acme/shop', true, 'acme/shop'),
            new PluginChainEntry(TargetsStoragePlugin::class, 'acme/shop', true),
        ]]],
    ]));
    $entry = fn (string $pluginClass, string $targetClass): array => [
        'pluginClass' => $pluginClass,
        'method' => 'run',
        'subject' => false,
        'targetClass' => $targetClass,
    ];
    $targets = $registry->getPluginTargets(TargetsRepository::class);

    expect($registry->getMethodsForTargets($targets, 'save', 'before'))->toBe([
        $entry(TargetsBasePlugin::class, TargetsStorageInterface::class),
        $entry(TargetsStoragePlugin::class, TargetsStorageInterface::class),
        $entry(TargetsRepositoryPlugin::class, TargetsRepository::class),
    ])
        ->and($registry->getMethodsForTargets($targets, 'save', 'after'))->toBeEmpty()
        ->and($registry->getMethodsForTargets($targets, 'find', 'before'))->toBeEmpty();
});

it('finds the hooks of targets that spell a method in another case', function (): void {
    $registry = targetsRegistry(
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
        targetsPlugin(TargetsIndexPlugin::class, TargetsIndexInterface::class, 'Save'),
    );
    $targets = $registry->getPluginTargets(TargetsRepository::class);

    foreach (['save', 'Save'] as $spelling) {
        expect(array_column($registry->getMethodsForTargets($targets, $spelling, 'before'), 'pluginClass'))
            ->toBe([TargetsStoragePlugin::class, TargetsIndexPlugin::class]);
    }
});

it('gives a plugin method once when it is reached through two targets', function (): void {
    // A plugin of a replaced class is registered on the replacement too
    $registry = targetsRegistry(
        targetsPlugin(TargetsBasePlugin::class, TargetsBaseRepository::class, 'save'),
        targetsPlugin(TargetsBasePlugin::class, TargetsRepository::class, 'save'),
    );
    $targets = $registry->getPluginTargets(TargetsRepository::class, [TargetsBaseRepository::class]);

    expect($registry->getMethodsForTargets($targets, 'save', 'before'))->toBe([[
        'pluginClass' => TargetsBasePlugin::class,
        'method' => 'run',
        'subject' => false,
        'targetClass' => TargetsBaseRepository::class,
    ]]);
});

it('orders two unrelated interfaces that hook the same method by the first registered plugin', function (): void {
    // The first plugin of the storage interface is registered first, but it is on another method
    $registry = targetsRegistry(
        targetsPlugin(TargetsCachedStoragePlugin::class, TargetsStorageInterface::class, 'find'),
        targetsPlugin(TargetsIndexPlugin::class, TargetsIndexInterface::class, 'Save'),
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
    );
    $targets = $registry->getPluginTargets(TargetsRepository::class);

    expect($targets)->toBe([TargetsStorageInterface::class, TargetsIndexInterface::class])
        ->and(array_column($registry->getMethodsForTargets($targets, 'save', 'before'), 'pluginClass'))
        ->toBe([TargetsIndexPlugin::class, TargetsStoragePlugin::class]);

    // Before and after hooks each have their own order
    $after = ['save' => ['pluginMethod' => 'run']];
    $registry = targetsRegistry(
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
        targetsPlugin(TargetsIndexPlugin::class, TargetsIndexInterface::class, 'Save'),
        new PluginDefinition(
            pluginClass: TargetsBasePlugin::class,
            targetClass: TargetsIndexInterface::class,
            afterMethods: ['Save' => ['pluginMethod' => 'run']],
        ),
        new PluginDefinition(
            pluginClass: TargetsCachedStoragePlugin::class,
            targetClass: TargetsStorageInterface::class,
            afterMethods: $after,
        ),
    );

    expect(array_column($registry->getMethodsForTargets($targets, 'save', 'before'), 'pluginClass'))
        ->toBe([TargetsStoragePlugin::class, TargetsIndexPlugin::class])
        ->and(array_column($registry->getMethodsForTargets($targets, 'save', 'after'), 'pluginClass'))
        ->toBe([TargetsBasePlugin::class, TargetsCachedStoragePlugin::class]);
});

it('puts a parent interface first also when its plugin was registered last', function (): void {
    $registry = targetsRegistry(
        targetsPlugin(TargetsCachedStoragePlugin::class, TargetsCachedStorageInterface::class, 'save'),
        targetsPlugin(TargetsIndexPlugin::class, TargetsIndexInterface::class, 'Save'),
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
    );
    $targets = $registry->getPluginTargets(TargetsRepository::class);

    // The unrelated interface keeps its place: interfaces are not ordered by how many parents they have
    expect(array_column($registry->getMethodsForTargets($targets, 'save', 'before'), 'pluginClass'))
        ->toBe([TargetsIndexPlugin::class, TargetsStoragePlugin::class, TargetsCachedStoragePlugin::class]);

    // Parent, child, unrelated: an order by depth would move the unrelated one before the child
    $registry = targetsRegistry(
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
        targetsPlugin(TargetsCachedStoragePlugin::class, TargetsCachedStorageInterface::class, 'save'),
        targetsPlugin(TargetsIndexPlugin::class, TargetsIndexInterface::class, 'Save'),
    );

    expect(array_column($registry->getMethodsForTargets($targets, 'save', 'before'), 'pluginClass'))
        ->toBe([TargetsStoragePlugin::class, TargetsCachedStoragePlugin::class, TargetsIndexPlugin::class]);
});

it('lists a class that has only an order list, when an interface of it has plugins', function (): void {
    $lists = new PluginArrangement(classLists: [
        TargetsBaseRepository::class => ['save' => ['before' => [OtherPlugins::class]]],
        TargetsRepository::class => ['save' => ['before' => [OtherPlugins::class]]],
    ]);
    $registry = targetsRegistry(
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
    );
    $registry->setArrangement($lists);
    $withoutPlugins = new PluginRegistry();
    $withoutPlugins->setArrangement($lists);

    expect($registry->getPluginTargets(TargetsRepository::class, [TargetsBaseRepository::class]))->toBe([
        TargetsStorageInterface::class,
        TargetsBaseRepository::class,
        TargetsRepository::class,
    ])
        ->and($withoutPlugins->getPluginTargets(TargetsRepository::class, [TargetsBaseRepository::class]))
        ->toBeEmpty();
});

it('sees a plugin that is registered after the first lookup', function (): void {
    $registry = targetsRegistry(
        targetsPlugin(TargetsStoragePlugin::class, TargetsStorageInterface::class, 'save'),
    );
    $plugins = fn (): array => array_column(
        $registry->getMethodsForTargets(
            [TargetsStorageInterface::class],
            'save',
            'before',
        ),
        'pluginClass',
    );
    $targets = fn (): array => $registry->getPluginTargets(TargetsRepository::class);

    expect($targets())->toBe([TargetsStorageInterface::class])
        ->and($plugins())->toBe([TargetsStoragePlugin::class]);

    $registry->register(
        targetsPlugin(TargetsBasePlugin::class, TargetsStorageInterface::class, 'save'),
    );
    $registry->register(targetsPlugin(TargetsRepositoryPlugin::class, TargetsRepository::class, 'save'));

    expect($targets())->toBe([TargetsStorageInterface::class, TargetsRepository::class])
        ->and($plugins())->toBe([TargetsStoragePlugin::class, TargetsBasePlugin::class]);

    // An order list, given after a lookup, counts too: for the order and for the targets
    $registry->setArrangement(new PluginArrangement(
        chains: [
            TargetsStorageInterface::class => ['save' => ['before' => [
                new PluginChainEntry(TargetsBasePlugin::class, 'acme/shop', true, 'acme/shop'),
                new PluginChainEntry(TargetsStoragePlugin::class, 'acme/shop', true),
            ]]],
        ],
        classLists: [TargetsBaseRepository::class => ['save' => ['before' => [OtherPlugins::class]]]],
    ));

    expect($plugins())->toBe([TargetsBasePlugin::class, TargetsStoragePlugin::class])
        ->and($registry->getPluginTargets(TargetsRepository::class, [TargetsBaseRepository::class]))
        ->toBe([TargetsStorageInterface::class, TargetsBaseRepository::class, TargetsRepository::class]);
});
