<?php

declare(strict_types=1);

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Exceptions\BindingConflictException;
use Marko\Core\Module\ModuleManifest;

// Test fixtures
interface PaymentInterface {}
class StripePayment implements PaymentInterface {}
class PayPalPayment implements PaymentInterface {}
class SquarePayment implements PaymentInterface {}

it('registers bindings from module manifest to container', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $module = new ModuleManifest(
        name: 'vendor/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        source: 'vendor',
    );

    $registry->registerModule($module);

    expect($container->get(PaymentInterface::class))
        ->toBeInstanceOf(StripePayment::class);
});

it('allows app module to override vendor module binding', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $vendorModule = new ModuleManifest(
        name: 'vendor/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        source: 'vendor',
    );

    $appModule = new ModuleManifest(
        name: 'app/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => PayPalPayment::class,
        ],
        source: 'app',
    );

    $registry->registerModule($vendorModule);
    $registry->registerModule($appModule);

    expect($container->get(PaymentInterface::class))
        ->toBeInstanceOf(PayPalPayment::class);
});

it('allows modules directory to override vendor binding', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $vendorModule = new ModuleManifest(
        name: 'vendor/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        source: 'vendor',
    );

    $modulesModule = new ModuleManifest(
        name: 'custom/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => SquarePayment::class,
        ],
        source: 'modules',
    );

    $registry->registerModule($vendorModule);
    $registry->registerModule($modulesModule);

    expect($container->get(PaymentInterface::class))
        ->toBeInstanceOf(SquarePayment::class);
});

it('allows app to override modules directory binding', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $modulesModule = new ModuleManifest(
        name: 'custom/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => SquarePayment::class,
        ],
        source: 'modules',
    );

    $appModule = new ModuleManifest(
        name: 'app/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => PayPalPayment::class,
        ],
        source: 'app',
    );

    $registry->registerModule($modulesModule);
    $registry->registerModule($appModule);

    expect($container->get(PaymentInterface::class))
        ->toBeInstanceOf(PayPalPayment::class);
});

it('throws BindingConflictException when same-priority modules bind same interface', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $vendorModule1 = new ModuleManifest(
        name: 'vendor/stripe',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        source: 'vendor',
    );

    $vendorModule2 = new ModuleManifest(
        name: 'vendor/paypal',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => PayPalPayment::class,
        ],
        source: 'vendor',
    );

    $registry->registerModule($vendorModule1);

    expect(fn () => $registry->registerModule($vendorModule2))
        ->toThrow(BindingConflictException::class);
});

it('includes both module names in BindingConflictException message', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $vendorModule1 = new ModuleManifest(
        name: 'vendor/stripe',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        source: 'vendor',
    );

    $vendorModule2 = new ModuleManifest(
        name: 'vendor/paypal',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => PayPalPayment::class,
        ],
        source: 'vendor',
    );

    $registry->registerModule($vendorModule1);

    $exception = null;

    try {
        $registry->registerModule($vendorModule2);
    } catch (BindingConflictException $e) {
        $exception = $e;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->getMessage())->toContain('vendor/stripe')
        ->and($exception->getMessage())->toContain('vendor/paypal');
});

it('includes resolution suggestions in BindingConflictException', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $vendorModule1 = new ModuleManifest(
        name: 'vendor/stripe',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        source: 'vendor',
    );

    $vendorModule2 = new ModuleManifest(
        name: 'vendor/paypal',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => PayPalPayment::class,
        ],
        source: 'vendor',
    );

    $registry->registerModule($vendorModule1);

    $exception = null;

    try {
        $registry->registerModule($vendorModule2);
    } catch (BindingConflictException $e) {
        $exception = $e;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->getSuggestion())->toContain('higher-priority module');
});

it('resolves interface to bound implementation via container', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $module = new ModuleManifest(
        name: 'vendor/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        source: 'vendor',
    );

    $registry->registerModule($module);

    // Container should resolve the interface to the bound implementation
    $instance = $container->get(PaymentInterface::class);

    expect($instance)->toBeInstanceOf(PaymentInterface::class)
        ->and($instance)->toBeInstanceOf(StripePayment::class);
});

it('marks classes as singletons from list-style singletons without registering a binding', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $module = new ModuleManifest(
        name: 'vendor/auth',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        singletons: [
            PaymentInterface::class,
        ],
        source: 'vendor',
    );

    $registry->registerModule($module);

    $instance1 = $container->get(PaymentInterface::class);
    $instance2 = $container->get(PaymentInterface::class);

    expect($instance1)->toBeInstanceOf(StripePayment::class)
        ->and($instance1)->toBe($instance2);
});

it('processes bindings in module load order', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    // Simulate the order modules are loaded by the dependency resolver
    // Modules at different priority levels are loaded in the order they're passed
    $vendorModule = new ModuleManifest(
        name: 'vendor/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => StripePayment::class,
        ],
        source: 'vendor',
    );

    $modulesModule = new ModuleManifest(
        name: 'custom/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => SquarePayment::class,
        ],
        source: 'modules',
    );

    $appModule = new ModuleManifest(
        name: 'app/payment',
        version: '1.0.0',
        bindings: [
            PaymentInterface::class => PayPalPayment::class,
        ],
        source: 'app',
    );

    // Process in load order (typically vendor -> modules -> app)
    $registry->registerModule($vendorModule);
    $registry->registerModule($modulesModule);
    $registry->registerModule($appModule);

    // Final binding should be from app (highest priority)
    expect($container->get(PaymentInterface::class))
        ->toBeInstanceOf(PayPalPayment::class);
});

it('uses a fallback when no module binds the interface', function (string|Closure $fallback): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $registry->registerFallbacks(new ModuleManifest(
        name: 'vendor/payment',
        version: '1.0.0',
        fallbacks: [PaymentInterface::class => $fallback],
        source: 'vendor',
    ));

    expect($container->has(PaymentInterface::class))->toBeTrue()
        ->and($container->get(PaymentInterface::class))->toBeInstanceOf(StripePayment::class);
})->with([
    'class string' => [StripePayment::class],
    'closure' => [fn (): Closure => fn (): PaymentInterface => new StripePayment()],
]);

it('uses a binding instead of a fallback', function (
    string $bindingSource,
    string $fallbackSource,
    bool $fallbackLoadsFirst,
): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $binder = new ModuleManifest(
        name: 'binder',
        version: '1.0.0',
        bindings: [PaymentInterface::class => PayPalPayment::class],
        source: $bindingSource,
    );
    $fallbacker = new ModuleManifest(
        name: 'fallbacker',
        version: '1.0.0',
        fallbacks: [PaymentInterface::class => StripePayment::class],
        source: $fallbackSource,
    );
    $modules = $fallbackLoadsFirst ? [$fallbacker, $binder] : [$binder, $fallbacker];

    foreach ($modules as $module) {
        $registry->registerModule($module);
    }

    foreach ($modules as $module) {
        $registry->registerFallbacks($module);
    }

    expect($container->get(PaymentInterface::class))->toBeInstanceOf(PayPalPayment::class);
})->with(function (): Generator {
    foreach (['vendor', 'modules', 'app'] as $bindingSource) {
        foreach (['vendor', 'modules', 'app'] as $fallbackSource) {
            foreach ([true, false] as $fallbackLoadsFirst) {
                $order = $fallbackLoadsFirst ? 'fallback first' : 'fallback last';

                yield "$bindingSource binding, $fallbackSource fallback, $order" => [
                    $bindingSource,
                    $fallbackSource,
                    $fallbackLoadsFirst,
                ];
            }
        }
    }
});

it('uses a map-style singletons entry instead of a fallback', function (): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $registry->registerModule(new ModuleManifest(
        name: 'vendor/binder',
        version: '1.0.0',
        singletons: [PaymentInterface::class => PayPalPayment::class],
        source: 'vendor',
    ));
    $registry->registerFallbacks(new ModuleManifest(
        name: 'app/fallbacker',
        version: '1.0.0',
        fallbacks: [PaymentInterface::class => StripePayment::class],
        source: 'app',
    ));

    expect($container->get(PaymentInterface::class))->toBeInstanceOf(PayPalPayment::class)
        ->and($container->get(PaymentInterface::class))->toBe($container->get(PaymentInterface::class));
});

it('uses the fallback of the higher tier', function (bool $higherLoadsFirst): void {
    $container = new Container();
    $registry = new BindingRegistry($container);

    $higher = new ModuleManifest(
        name: 'app/payment',
        version: '1.0.0',
        fallbacks: [PaymentInterface::class => PayPalPayment::class],
        source: 'app',
    );
    $lower = new ModuleManifest(
        name: 'vendor/payment',
        version: '1.0.0',
        fallbacks: [PaymentInterface::class => StripePayment::class],
        source: 'vendor',
    );

    foreach ($higherLoadsFirst ? [$higher, $lower] : [$lower, $higher] as $module) {
        $registry->registerFallbacks($module);
    }

    expect($container->get(PaymentInterface::class))->toBeInstanceOf(PayPalPayment::class);
})->with([
    'higher tier first' => [true],
    'higher tier last' => [false],
]);

it('throws when two modules of the same tier declare a fallback for the same interface', function (): void {
    $registry = new BindingRegistry(new Container());

    $registry->registerFallbacks(new ModuleManifest(
        name: 'vendor/stripe',
        version: '1.0.0',
        fallbacks: [PaymentInterface::class => StripePayment::class],
        source: 'vendor',
    ));

    $exception = null;

    try {
        $registry->registerFallbacks(new ModuleManifest(
            name: 'vendor/paypal',
            version: '1.0.0',
            fallbacks: [PaymentInterface::class => PayPalPayment::class],
            source: 'vendor',
        ));
    } catch (BindingConflictException $e) {
        $exception = $e;
    }

    expect($exception)->not->toBeNull()
        ->and($exception->getMessage())
        ->toContain(PaymentInterface::class)
        ->toContain('vendor/stripe')
        ->toContain('vendor/paypal')
        ->toContain('no module binds')
        ->and($exception->getSuggestion())->toContain('bindings')->toContain('app');
});
