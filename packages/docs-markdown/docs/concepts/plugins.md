---
title: Plugins
description: Intercept and modify method behavior without replacing entire classes.
---

Plugins let you modify the input or output of any public method on any class — without replacing the class itself. They're the fine-grained counterpart to [Preferences](/docs/concepts/preferences/).

## Plugin Types

Marko supports two plugin types:

| Type | When It Runs | What It Can Do |
|---|---|---|
| **Before** | Before the original method | Modify input arguments |
| **After** | After the original method | Modify the return value |

:::note
Marko intentionally does **not** support Around plugins. Around plugins (which wrap the entire method) are a common source of hard-to-debug issues in other frameworks. Before + After covers all legitimate use cases with better clarity.
:::

## Creating a Plugin

A plugin is a class with the `#[Plugin]` attribute targeting the class you want to intercept. Methods use `#[Before]` and `#[After]` attributes. The method name is the target method name — the attribute determines whether it runs before or after.

```php title="PostRepositoryPlugin.php"
<?php

declare(strict_types=1);

namespace App\MyApp\Plugin;

use App\Blog\Repository\PostRepository;
use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;

#[Plugin(target: PostRepository::class)]
class PostRepositoryPlugin
{
    /**
     * Runs before getPost() — return null to pass through, return an array to modify
     * the arguments, or return a non-null non-array value to short-circuit entirely.
     */
    #[Before]
    public function getPost(int $id): null
    {
        // Log or validate the input without changing anything
        return null;
    }

    /**
     * Runs after find() — receives the result, then the arguments (possibly modified by before plugins).
     */
    #[After]
    public function find(
        mixed $result,
        int $id,
    ): mixed {
        // Enrich the result
        $result['retrieved_at'] = time();

        return $result;
    }
}
```

Plugins are discovered automatically from module `src/` directories — no manual registration needed.

:::note[Migration note]
Previously, plugin methods used `before`/`after` prefixes (e.g., `beforeSave`). The method name now matches the target directly. A leftover `beforeSave()` hooks a method called `beforeSave` and stops boot: see [Hooks That Can Never Run](#hooks-that-can-never-run).
:::

### Method Naming

The method name is the target method name. The attribute determines timing:

- `#[Before]` on a method named `save` — runs before `save()`
- `#[After]` on a method named `save` — runs after `save()`

For `before` plugins, parameters match the original method's signature. There are three possible return behaviors:

- Return `null` — pass through and continue to the original method unchanged
- Return an `array` — replace the method's arguments with the array values before calling the original method. It must hold one value for every parameter of the method, including optional ones, or a `PluginArgumentCountException` is thrown
- Return any other non-null value — short-circuit: the original method is skipped and this value becomes the result

**Argument modification example** — return an array to replace the arguments:

```php
#[Before]
public function applyDiscount(
    float $price,
    int $quantity,
): null|array
{
    // Apply bulk discount when ordering 10 or more
    if ($quantity >= 10) {
        return [$price * 0.9, $quantity]; // 10% discount on price
    }

    return null; // No modification — continue with original arguments
}
```

**Short-circuit example** — return a non-null, non-array value to skip the original method:

```php
#[Before]
public function show(string $slug): ?string
{
    // Redirect old slugs to the canonical one
    if ($slug === 'old-post') {
        return 'new-post'; // Short-circuit — original method is never called
    }

    return null; // Continue to original method
}
```

For `after` plugins, the first parameter is the result from the original method, followed by the arguments (possibly modified by before plugins). Return the (possibly modified) result.

### Hooks That Can Never Run

Every hook must name a method the target declares. If it does not, the application refuses to boot (and `marko discovery:cache` fails) with a `PluginException` that names the plugin, the hook, and the target:

```text
Plugin 'App\Blog\Plugin\PostSavePlugin' hooks 'App\Blog\Repository\PostRepository::beforeSave()' with #[Before] on 'App\Blog\Plugin\PostSavePlugin::beforeSave()', but 'App\Blog\Repository\PostRepository' has no method beforeSave()
  Suggestion: Did you mean save()? Rename the plugin method, or use #[Before(method: 'save')]
```

This is the usual result of a leftover `beforeSave()` method name: without `method: 'save'`, the plugin hooks a method called `beforeSave`. When the target has a method with a similar name, as here, the suggestion is the fix: a typo such as `indx()` for `index()` gets one too, and a hook that already sets `method:` is told to correct that value. A name that differs only in its accessor prefix, such as `getName()` for `setName()`, is not similar: a removed getter gets the advice for a removed method.

A hook that can never run is also refused when:

- the name differs in case from the target's method (`getpost` for `getPost()`)
- the method is declared only by a subclass, an implementation, or a Preference: target that class instead
- the method exists but is protected, private, static, or the constructor
- the name is a public property of the target: plugins intercept methods, not properties

A `__call()` on the target does not count as a method.

The target itself is checked too. A `#[Plugin(target: ...)]` that names an existing class or interface in the wrong case, or by a `class_alias`, stops the boot with a `PluginException` that gives the right name. A leading backslash is ignored.

## Advanced: Explicit Method Targeting

When you need both a `before` and an `after` interceptor for the same target method inside one plugin class, you cannot give two methods the same name. Use the `method:` parameter to specify the target method while giving each plugin method a distinct name.

```php title="OrderAuditPlugin.php"
<?php

declare(strict_types=1);

namespace App\MyApp\Plugin;

use App\Commerce\Service\OrderService;
use App\Commerce\ValueObject\PaymentRequest;
use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;

#[Plugin(target: OrderService::class)]
class OrderAuditPlugin
{
    /**
     * Runs before processPayment() — method name is completely different from target.
     */
    #[Before(method: 'processPayment')]
    public function auditPaymentCompliance(PaymentRequest $request): null
    {
        // Validate compliance rules before payment is processed
        return null;
    }

    /**
     * Runs after processPayment() — receives result then original arguments.
     */
    #[After(method: 'processPayment')]
    public function logPaymentOutcome(
        mixed $result,
        PaymentRequest $request,
    ): mixed {
        // Record the outcome for auditing
        return $result;
    }
}
```

The `method:` parameter accepts the exact target method name. The plugin method name can be anything.

## Plugin Execution Order

When multiple plugins target the same method:

1. All `before` plugins run, in [their order](#the-order-without-a-list)
2. The original method runs (unless a before plugin short-circuited)
3. All `after` plugins run, ordered the same way as `before` plugins

When a `before` plugin short-circuits, its value is returned straight away: the remaining `before` plugins, the original method, and every `after` plugin are skipped.

### After Plugin Result Chaining

When multiple after plugins target the same method, each plugin's return value becomes the next plugin's `$result` input. The plugins form a chain — the final result is whatever the last after plugin returns.

Say `ScoreService::score()` returns `10`, one plugin doubles the result, and another adds a bonus of `5`. With the doubling plugin first, the result is `25`. In the other order, it is `30`. An [order list](#order-lists) picks one:

```php title="app/scoring/module.php"
<?php

declare(strict_types=1);

use App\Scoring\Plugin\AddBonusPlugin;
use App\Scoring\Plugin\DoubleScorePlugin;
use App\Scoring\Service\ScoreService;
use Marko\Core\Plugin\OtherPlugins;

return [
    'plugins' => [
        ScoreService::class => [
            'score' => [
                'after' => [
                    DoubleScorePlugin::class, // 10 → 20
                    AddBonusPlugin::class,    // 20 → 25
                    OtherPlugins::class,
                ],
            ],
        ],
    ],
];
```

## Plugin Order

You don't need to configure anything to have several plugins on one method. They run in a fixed order, and you write a list only when that order is wrong.

A plugin on a class that a Preference replaces is ordered together with the plugins on the replacement (see [Plugins on a replaced class](#plugins-on-a-replaced-class)).

The next sections use one store example. `OrderService::place()` has four `before` plugins. The three vendor modules load in the order shown:

| Plugin | Module | Where it lives |
|---|---|---|
| `ReserveStockPlugin` | `acme/inventory` | `vendor/` |
| `GiftNotePlugin` | `acme/gift-wrap` | `vendor/` |
| `LoyaltyPlugin` | `acme/loyalty` | `vendor/` |
| `FraudCheckPlugin` | `app/store` | `app/` |

Each one is an ordinary plugin. It says nothing about order:

```php title="app/store/src/Plugin/FraudCheckPlugin.php"
<?php

declare(strict_types=1);

namespace App\Store\Plugin;

use Acme\Store\Service\OrderService;
use Acme\Store\ValueObject\Order;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;

#[Plugin(target: OrderService::class)]
class FraudCheckPlugin
{
    #[Before]
    public function place(Order $order): null
    {
        // Throw here to stop a suspicious order
        return null;
    }
}
```

### The Order Without a List

Plugins with no list run in this order:

1. **Tier** --- plugins from `vendor/` modules, then `modules/`, then `app/`
2. **Module load order** --- within one tier, the order in which the modules load (see [`composer.json` `require` and `sequence`](/docs/concepts/modularity/#module-composition))
3. **Class name** --- within one module, by full class name, namespace included

Two plugins never conflict here. In the store, the three vendor plugins run first, and `FraudCheckPlugin` runs last because it is in `app/`.

### Plugins on a Class and Its Interfaces

A class can have plugins on itself and on several of its interfaces. All of them run, once each, whether code asks for an interface or for the class.

Say `ProductRepository` implements `ProductStorage` and `SearchIndex`, and both declare `save()`. `LogSavePlugin` targets `ProductStorage`, and `CleanNamePlugin` targets `SearchIndex`. A call to `save()` runs both.

The plugins of one target run together, in the order above. The targets run in this order:

1. A parent interface, then the interface that extends it
2. Interfaces, then the class
3. Unrelated interfaces by their first plugin on the method: tier, then module load order, then class name

So an `app/` plugin on an interface runs before a `vendor/` plugin on the class. An [order list on the class](#a-list-on-a-class) changes that.

### Order Lists

The store wants the fraud check first and the stock reservation last. An order list in `module.php` says so:

```php title="app/store/module.php"
<?php

declare(strict_types=1);

use Acme\Inventory\Plugin\ReserveStockPlugin;
use Acme\Store\Service\OrderService;
use App\Store\Plugin\FraudCheckPlugin;
use Marko\Core\Plugin\OtherPlugins;

return [
    'plugins' => [
        OrderService::class => [
            'place' => [
                'before' => [
                    FraudCheckPlugin::class,
                    OtherPlugins::class,
                    ReserveStockPlugin::class,
                ],
            ],
        ],
    ],
];
```

The list is in run order. The keys are:

- the plugin's **target**, written as in `#[Plugin(target: ...)]`, class or interface (a [list on a class](#a-list-on-a-class) also orders the plugins of its interfaces)
- the **method** on that target
- `before` or `after`

`OtherPlugins::class` is a marker. It stands for every plugin the list does not name. Those plugins run at that spot, in the [order they would have without a list](#the-order-without-a-list). Here `GiftNotePlugin` and `LoyaltyPlugin` run at the marker, and a plugin you install next month runs there too.

Every list needs the marker exactly once. Put it first, between two plugins, or last.

### When Two Modules List the Same Method

Lists are never merged. For one method and timing, the list from the highest tier wins: `app/` beats `modules/`, and `modules/` beats `vendor/`.

Say `acme/inventory` ships its own list, to keep the stock reservation last:

```php title="vendor/acme/inventory/module.php"
<?php

declare(strict_types=1);

use Acme\Inventory\Plugin\ReserveStockPlugin;
use Acme\Store\Service\OrderService;
use Marko\Core\Plugin\OtherPlugins;

return [
    'plugins' => [
        OrderService::class => [
            'place' => [
                'before' => [
                    OtherPlugins::class,
                    ReserveStockPlugin::class,
                ],
            ],
        ],
    ],
];
```

The list in `app/store` replaces it completely. Nothing from the vendor list carries over.

:::caution
If your list leaves out a plugin that the replaced list placed, that plugin runs at **your** marker like any other. There is no error. If the app list above named only `FraudCheckPlugin`, then `ReserveStockPlugin` would run at the marker, ahead of the gift note and loyalty plugins. Before you replace a list, look at it with [`marko plugin:list`](#listing-plugins), and keep the positions that matter.
:::

Mistakes inside a replaced list are ignored too: a missing marker, a plugin named twice, or a plugin that was renamed. The target class, the method name, and the shape of the entry are still checked in every list.

Two lists for the same method and timing in the **same** winning tier stop the boot, because neither one is more important. To settle it, write one list in a higher tier. Two tied lists in a lower tier are no problem once a higher list replaces them both.

### A List on a Class

A list on a class is optional. It orders **all** plugins that run on that method of the class, also those of its interfaces. `OtherPlugins::class` stands for the rest, which keep the order they would have without this list.

In the `ProductRepository` [example](#plugins-on-a-class-and-its-interfaces), say `AuditSavePlugin` also targets `ProductStorage`, and all three plugins are in `acme/catalog`. Without a list, they run as `AuditSavePlugin`, `LogSavePlugin`, and `CleanNamePlugin`: `AuditSavePlugin` is first by class name, so `ProductStorage` goes first. This list runs `CleanNamePlugin` first:

```php title="app/store/module.php"
<?php

declare(strict_types=1);

use Acme\Catalog\CleanNamePlugin;
use Acme\Catalog\ProductRepository;
use Marko\Core\Plugin\OtherPlugins;

return [
    'plugins' => [
        ProductRepository::class => [
            'save' => [
                'before' => [
                    CleanNamePlugin::class,
                    OtherPlugins::class,
                ],
            ],
        ],
    ],
];
```

A list on a class beats a list on its interface for that class, whatever tier each is from. A vendor's list on the class beats the app's list on the interface. To have the last word, write your list on the class.

The list belongs to that class. Another class bound to the interface uses the interface's list or the default order. A [Preference](/docs/concepts/preferences/) on the class keeps the list.

## Turning Plugins Off and On

Any module can turn off a plugin, including a plugin from another module. You don't edit vendor code.

For **one method**, use `disabled` next to the order list:

```php title="app/store/module.php"
<?php

declare(strict_types=1);

use Acme\GiftWrap\Plugin\GiftNotePlugin;
use Acme\Store\Service\OrderService;

return [
    'plugins' => [
        OrderService::class => [
            'place' => [
                'disabled' => [GiftNotePlugin::class],
            ],
        ],
    ],
];
```

For **every method the plugin acts on**, use `disabledPlugins`:

```php title="app/store/module.php"
<?php

declare(strict_types=1);

use Acme\Loyalty\Plugin\LoyaltyPlugin;

return [
    'disabledPlugins' => [LoyaltyPlugin::class],
];
```

`enabled` and `enabledPlugins` turn a plugin back on after another module turned it off. A plugin is on unless something says otherwise.

A switch covers both the `before` and the `after` of the plugin on that method. A plugin that is off does not run, even when a list names it. That is not an error.

Under `plugins`, name the target the plugin was written for. To turn off `LogSavePlugin` on `ProductRepository`, put `disabled` under `ProductStorage`, which turns it off for every class that implements it. `disabled` or `enabled` under the class is an error that names the interface.

### Which Statement Wins

For one plugin on one method:

1. **The highest tier decides.** Only statements from the highest tier that says anything count. An app `disabledPlugins` beats a vendor `enabled` for one method.
2. **Within one module, the method beats the whole plugin.** A module can say "off everywhere, except on `place()`".
3. **Two modules in the deciding tier that disagree stop the boot.** This also holds when one speaks of the method and the other of the whole plugin.
4. **One module in the deciding tier that says both on and off at the same level stops the boot.**

This app turns a plugin off everywhere except on `place()`:

```php title="app/store/module.php"
<?php

declare(strict_types=1);

use Acme\Loyalty\Plugin\LoyaltyPlugin;
use Acme\Store\Service\OrderService;

return [
    'plugins' => [
        OrderService::class => [
            'place' => [
                'enabled' => [LoyaltyPlugin::class],
            ],
        ],
    ],
    'disabledPlugins' => [LoyaltyPlugin::class],
];
```

A plugin that is off is not registered, so a problem that only shows at registration, such as a [final target](#constraints), does not stop the boot. The plugin class itself is still read. A mistake in its attributes, such as an argument `#[Before]` does not accept, or a target written in the wrong case, stops the boot even when the plugin is off.

## Optional Plugins

A list or switch can name a plugin from a package that may not be installed, and the `plugins` key can name such a target. List that package under `suggest` in the `composer.json` of the module whose `module.php` names the plugin:

```json title="app/store/composer.json"
{
    "name": "app/store",
    "suggest": {
        "acme/gift-wrap": "Adds gift notes to orders"
    },
    "autoload": {
        "psr-4": {
            "App\\Store\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

When `acme/gift-wrap` is not installed, and no enabled module has that name, entries that name its classes are dropped, and `marko discovery:cache` lists them under `skipped files`. Without the `suggest` line, a class that does not exist stops the boot. So does a missing class in a package that **is** installed or is an enabled module, because the name must be wrong. A disabled module counts as not installed.

Marko finds the package from the namespace: `Acme\GiftWrap\Plugin\GiftNotePlugin` belongs to `acme/gift-wrap`. The first two parts are the vendor and the package, and hyphens and case are ignored. A package whose namespace does not follow this is not matched.

Two other entries are dropped without an error:

- A plugin whose own class file discovery [skipped](/docs/packages/core/#skipped-files) because an optional package is missing
- A plugin of a disabled module, also when its class cannot be loaded

## What Stops the Boot

Plugin mistakes in `module.php` stop the boot and `marko discovery:cache` with a `PluginException` that names the module and says what to write:

- A winning list without `OtherPlugins::class`, with it twice, or with a plugin twice
- `OtherPlugins::class` in `disabled`, `enabled`, `disabledPlugins`, or `enabledPlugins`
- A target class that does not exist, or a method that neither that class nor its Preference replacement has (a target class from a [suggested package](#optional-plugins) is skipped instead)
- An entry in a winning list, or in any switch, that is not an existing class, is not a plugin, or does not act on that target, method, and timing (see [Optional Plugins](#optional-plugins) for the exception). A list on a class can also name the plugins of its interfaces
- A `disabled` or `enabled` entry under a class that names a plugin of one of its interfaces
- An entry in a winning list, or in any switch, that names a plugin discovery cannot find in its enabled module: it is outside `src/`, or is not the first class in its file
- Two lists for one method and timing in the winning tier
- Two modules in the deciding tier that disagree on a switch, or one module that contradicts itself
- A key other than `before`, `after`, `disabled`, and `enabled` under a method, one of these four directly under the class with the method name left out, or a value with the wrong shape

Switches are all checked, also one that a higher tier overrules.

### When the Mistake Is in a Module You Did Not Write

The error shows the module and the path of the file with the mistake. Don't edit a file in `vendor/`: the next `composer update` overwrites it. What you can do depends on the mistake:

- **A mistake inside an order list** --- write your own list for that method in `app/`. It replaces the vendor's list, and only the winning list is checked.
- **Two vendor modules that disagree**, on a list or on a switch --- write your own list or switch in `app/`. It settles the conflict.
- **A switch that names a missing plugin, a missing target class or method, an entry with the wrong shape, or a plugin that still uses `sortOrder`** --- your app cannot overrule these. Update the module, or report the problem to its author. Until it is fixed, stay on the last version that worked, or remove the module.

## Listing Plugins

`marko plugin:list` shows the plugins on each method in run order, and which module decided each position. Under a class, it shows all plugins that run on it, also those of its interfaces. It changes nothing. You can narrow it down by class, short or full, and by method:

```bash
marko plugin:list
marko plugin:list OrderService
marko plugin:list OrderService::place
```

With the lists from `app/store` and `acme/inventory` above:

```text
Acme\Store\Service\OrderService::place()
  before (order set by app/store)
    1. App\Store\Plugin\FraudCheckPlugin          app/store        placed by app/store
    2. Acme\GiftWrap\Plugin\GiftNotePlugin        acme/gift-wrap   at the marker
    3. Acme\Loyalty\Plugin\LoyaltyPlugin          acme/loyalty     at the marker
    4. Acme\Inventory\Plugin\ReserveStockPlugin   acme/inventory   placed by app/store
    Replaced list of acme/inventory:
       (other plugins)
       Acme\Inventory\Plugin\ReserveStockPlugin
```

A plugin that is off has a `-` instead of a number, and shows who turned it off. Here `app/store` also disables the gift note:

```text
Acme\Store\Service\OrderService::place()
  before (order set by app/store)
    1. App\Store\Plugin\FraudCheckPlugin          app/store        placed by app/store
    -  Acme\GiftWrap\Plugin\GiftNotePlugin        acme/gift-wrap   disabled by app/store
    2. Acme\Loyalty\Plugin\LoyaltyPlugin          acme/loyalty     at the marker
    3. Acme\Inventory\Plugin\ReserveStockPlugin   acme/inventory   placed by app/store
    Replaced list of acme/inventory:
       (other plugins)
       Acme\Inventory\Plugin\ReserveStockPlugin
```

A plugin that a module turned back on shows `enabled by` and the module name after its position.

A plugin of an interface shows `from` and the interface name. In this output, `app/store` lists `StampPlugin`, a plugin on the class itself, first on `ProductRepository`, and disables `LogSavePlugin` under `ProductStorage`:

```text
Acme\Catalog\ProductRepository::save()
  before (order set by app/store)
    1. Acme\Catalog\StampPlugin       acme/catalog   placed by app/store
    2. Acme\Catalog\AuditSavePlugin   acme/catalog   at the marker, from Acme\Catalog\ProductStorage
    -  Acme\Catalog\LogSavePlugin     acme/catalog   disabled by app/store, from Acme\Catalog\ProductStorage
    3. Acme\Catalog\CleanNamePlugin   acme/catalog   at the marker, from Acme\Catalog\SearchIndex
```

A class that only has plugins on its interfaces must be asked for by its full name, in quotes:

```bash
marko plugin:list 'Acme\Catalog\ProductRepository'
```

## Receiving the Intercepted Instance

A plugin normally does not know which instance a call ran on. When one plugin intercepts several live instances of the same target (non-shared bindings such as several connections, cache stores or log channels), mark the **first** parameter of a `#[Before]` or `#[After]` method with `#[Subject]` and it receives the intercepted instance. The rest of the signature is unchanged: a before plugin then takes the target's arguments, and an after plugin takes `$result` and then the arguments. Plugins without `#[Subject]` are unaffected.

```php title="QueryLogPlugin.php"
<?php

declare(strict_types=1);

namespace App\MyApp\Plugin;

use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Attributes\Subject;
use Marko\Database\Connection\ConnectionInterface;

#[Plugin(target: ConnectionInterface::class)]
class QueryLogPlugin
{
    #[Before]
    public function query(
        #[Subject] ConnectionInterface $connection,
        string $sql,
        array $bindings = [],
    ): null {
        // $connection is the instance this call is running on
        return null;
    }

    #[After(method: 'query')]
    public function logQuery(
        #[Subject] ConnectionInterface $connection,
        array $result,
        string $sql,
        array $bindings = [],
    ): array {
        // $connection is the instance that ran the query
        return $result;
    }
}
```

A before plugin that returns an array still returns only the **target's** arguments. The subject is not part of it.

The subject is the object the application holds for that service: the interceptor the container returned, for interface targets and concrete-class targets alike. So `$subject === $injectedInstance` holds and its state is current. Calls a plugin makes on the subject go back through the plugin chain. A plugin must therefore not call the method it is hooked on, because that recurses. Calling other methods is fine, and those calls are intercepted like any other call.

For a singleton target you do not need `#[Subject]`: injecting the target's interface through the plugin's constructor still works.

### Subject Errors

Discovery throws a `PluginException` when `#[Subject]` is misused:

| Mistake | Message |
|---------|---------|
| Not on the first parameter (this includes two `#[Subject]` parameters) | `Parameter '$x' at position N of 'Plugin::method()' is marked #[Subject], but #[Subject] is only allowed on the first parameter` |
| On a variadic or by-reference parameter | `... is marked #[Subject], but #[Subject] cannot be variadic or passed by reference` |
| On a method that is neither `#[Before]` nor `#[After]` | `... is marked #[Subject], but 'method()' has neither #[Before] nor #[After], so the subject would never be passed` |
| Declared type cannot hold the target | `Parameter '$x' of 'Plugin::method()' is marked #[Subject] and declared as 'Type', which cannot hold the intercepted 'Target'` |

The declared type may be omitted, `object`, `mixed`, the target, one of its parent classes or interfaces, or a union containing one of those.

## Targeting Interfaces

Plugins can target interfaces, not just concrete classes. This is the **recommended approach** — it keeps your plugin decoupled from specific implementations and survives a changed binding.

```php title="HasherPlugin.php"
<?php

declare(strict_types=1);

namespace App\MyApp\Plugin;

use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Hashing\Contracts\HasherInterface;

#[Plugin(target: HasherInterface::class)]
class HasherPlugin
{
    #[Before]
    public function hash(string $value): null
    {
        // Runs before hash() on ANY HasherInterface implementation —
        // BcryptHasher, Argon2Hasher, or a custom one bound in module.php.
        return null;
    }
}
```

When a plugin targets an interface, it fires regardless of which concrete implementation is resolved — whether via a binding, a fallback, a Preference on the bound class, or autowiring. This means changing the binding from `BcryptHasher` to `Argon2Hasher` won't silently break your plugin.

:::tip[Interface vs concrete targeting]
- **Target the interface** when your plugin applies to the behavior contract (e.g., logging all hash operations)
- **Target the concrete class** when your plugin is specific to one implementation (e.g., tuning bcrypt cost)
:::

### Plugins on a replaced class

A plugin on a class that a Preference replaces also runs on the final replacement. A Preference replaces a class, so the plugin's target is a class here. The replacement must extend or implement it, or boot fails with a `PluginException`.

Boot also fails when the replacement is final, or overrides a hooked method as final. A plugin that is [off](#turning-plugins-off-and-on) is not checked.

Plugins on the replaced class and on the replacement run as one group on the replacement. For [order lists](#order-lists) and switches, the two class names mean the same target. A list under either name orders all of them, and a list under each name in one tier is two lists for one method, which stops the boot. `marko plugin:list` shows them under the replacement, and you can filter by either name.

### Other interfaces of the target

The wrapper the container returns for an interface plugin also implements the other interfaces of the concrete class behind it. Say a plugin targets `ConnectionInterface` (as `marko/debugbar` does) and the real connection also implements `TransactionInterface`. Code that checks `$connection instanceof TransactionInterface`, or injects `TransactionInterface`, still works.

Only methods with plugins go through the plugin chain, including those of the other plugged interfaces. Other methods of those interfaces are passed straight to the real object. So are reads and writes of their properties, and plugins do not run for properties.

An interface is left out, and the wrapper then does not implement it, when any of these hold:

- it is a PHP built-in interface, or extends one
- it has a property that clashes with a different declaration of the same property on an interface the wrapper already implements, or between two parents of that interface
- it declares a constructor, a static method, a method that returns by reference, a method that returns `static`, a method whose name the interceptor reserves for itself, or a parameter whose default is an object
- its methods or constants clash with those of another interface the wrapper implements

An interface that is left out can still be injected. Asking for it, or for the concrete class by name, gets a subclass of the real object's class instead of the wrapper, and the subclass runs all plugins. If the class is `final`, asking for an interface that is left out throws a `PluginException` that says to remove `final`. Asking for a plugged interface the wrapper implements, or for the final class by name, still gives the wrapper. See [What gets generated](#what-gets-generated).

### Constraints

- **Final classes and final methods cannot be targeted directly.** `final` forbids extending the class or overriding the method, which is how a concrete-class interceptor works. Marko refuses the plugin when it registers it, at boot, and names the plugin, class and method. Target an interface the class implements instead: the interface interceptor wraps the instance rather than extending it, so a final class is fine there, as long as it is injected by that interface. See the next constraint.
- **Some classes cannot be injected by name while their interface has a plugin.** Asking for the class by name needs a subclass. A class that cannot be extended gets the wrapper instead, and the wrapper is not an instance of the class. Code that declares such a class as its type, a constructor parameter for example, gets a `TypeError` from PHP. This holds for:
    - a final class, a class with a final hooked method, an anonymous class, and a class that extends a PHP built-in class
    - a class whose own hooked method has an object default, returns by reference, takes a parameter by reference or returns `never`
    - a class that uses a method or property name the interceptor reserves

  For a final class, remove `final`, or ask for the interface. For the other classes, ask for the interface. A final class also throws a `PluginException` that says to remove `final` when code asks for an interface the wrapper leaves out.
- **A class with plugins of its own is always handed out as a subclass**, also when an interface is asked for. So it must be a class that can be extended (see the list above). A `final` class cannot have plugins of its own.
- **Some method names cannot be used.** A plugged interface cannot be wrapped when it declares a static method, a constructor, or a method whose name the interceptor uses itself, such as `getPluginTarget()`. A class that needs a subclass cannot have a non-private method or property with such a name. Marko throws a `PluginException` that names the method or property when it builds the interceptor, at the first request for the service. Rename it, or put the plugins on another interface that does not declare it.
- **Methods with by-reference parameters or a by-reference return cannot be hooked.** Plugins get arguments by value, so the caller's variable would silently not change. Marko refuses the plugin when it registers it, at boot, with a `PluginException`. Other methods of the same class or interface can be hooked, and the by-reference method still works. Hook another method, or replace the class with a [Preference](/docs/concepts/preferences/).
- **Intercepted methods cannot use object defaults.** The interceptor re-declares each intercepted method with the same default values, so a caller who omits an argument gets exactly the default you wrote. Scalars, arrays, enum cases and constants are all supported. A `new Foo()` default cannot be reproduced, so Marko throws a `PluginException` when it generates the interceptor. Use a nullable parameter instead: `?Foo $foo = null`, then `$foo ??= new Foo()` in the method body.

## How Plugins Work

When the container resolves a class or interface that has plugins registered, it generates an **interceptor class** at runtime. The interceptor wraps the real instance and routes method calls through the plugin chain.

### The interception flow

```
Container resolves HasherInterface
    → Finds BcryptHasher (via binding, fallback or Preference)
    → Checks: any plugins for BcryptHasher or its interfaces?
    → Yes → Generates an interceptor class that implements HasherInterface
            (and the other interfaces of BcryptHasher)
    → Returns the interceptor (which wraps BcryptHasher internally)

Your code calls $hasher->hash('password')
    → Interceptor runs before plugins (in plugin order)
    → Interceptor calls BcryptHasher::hash('password')
    → Interceptor runs after plugins (in plugin order)
    → Returns the final result
```

### What gets generated

Interceptor classes are generated in memory (via `eval`) — no files are written to disk. Each generated class is cached for the duration of the request so generation only happens once per target.

The `eval` is not an injection point. Everything in the generated code comes from reflecting classes that are already installed: class, method and parameter names and types, plus default values written out with `var_export`. No request, user, database or config data reaches it, so changing what it evaluates means changing installed PHP code, which can already run anything. Hosts that block `eval` outright, for example with a hardening extension such as Snuffleupagus, cannot run plugins.

The strategy depends on the target:

| Target | Strategy |
|---|---|
| Interface (e.g., `HasherInterface`) | Generated class `implements` the interface and the other interfaces of the concrete class behind it, so `instanceof` checks on the plugged service keep working |
| Non-final concrete class, readonly or not | Generated class `extends` the concrete class --- works even when the constructor has mandatory promoted dependencies resolved via DI |
| Final class, or a hook on a final method | Error at registration — target the interface instead |
| Hook on a method the target does not declare, or one that is not public and non-static | Error at registration — [hook a method the target declares](#hooks-that-can-never-run) |
| Target written in the wrong case, or by a `class_alias` | Error at discovery — use the declared name |
| Hook on a method with a by-reference parameter or return | Error at registration — hook another method, or use a Preference |

An interface plugin gives one of two objects, depending on what is requested:

- **A wrapper**, when the requested type is a plugged interface, or another interface the wrapper implements. The wrapper holds the real object and is not an instance of its class.
- **A subclass of the real object's class**, when the requested type is the class itself, or an interface the wrapper leaves out, and always when the class has plugins of its own. The subclass is an instance of the class, so it can be injected where the class is type-hinted.

A method of the plugged interface that returns `static` gives back an interceptor, so plugins keep running in a fluent chain. If the target returns a copy of itself, the copy is wrapped too.

The wrapper declares the properties of the plugged interface and of the other interfaces it implements, and passes reads and writes to the real object. Plugins do not run for properties.

A subclass also intercepts the calls the object makes to its own hooked methods, as a plugin on the class does. A wrapper does not, because the real object calls itself. A plugin runs once per service in both cases. Where a class cannot be extended, it gets a wrapper (see Constraints).

In all cases, the generated class implements `PluginInterceptedInterface`, which provides `getPluginTarget()` for code that needs access to the underlying real instance, and `getPluginTargetClasses()`, which returns the classes and interfaces whose plugins it runs. You rarely need either, because `instanceof` works on the returned object. For a subclass, whether the plugin targets the class or its interface, the returned object is not the instance the interceptor was created from: the interceptor itself holds the state, and `getPluginTarget()` returns the original it was copied from. Do not read state from the original.

### Closure bindings

Plugins run on the object a closure binding returns, also when the closure is bound under another class, an interface without plugins or a plain name. All plugins of the object's class and interfaces run, and those of the class the closure is bound under. An interceptor that the closure returns is handed back as it is when it already runs them all, and is replaced otherwise, so no plugin runs twice.

If the object was usable as what was asked for, the interceptor would not be, and the class cannot be extended (a final class, for example), Marko throws a `PluginException`. It does the same when the closure is bound under another name, and returns a class that cannot be extended (final or anonymous, for example) for a class with plugins. Remove `final`, or ask for the plugged interface.

A closure should build the object rather than return one that is shared elsewhere, because a subclass interceptor holds a copy of its state.

### Zero overhead for non-plugged classes

If no plugins are registered for a class or its interfaces, the container returns the real instance directly — no interceptor, no wrapping, no overhead.

## When to Use Plugins

Plugins are ideal for **cross-cutting concerns**:

- Adding logging to specific methods
- Transforming data before it's saved
- Adding validation before an action
- Enriching return values with additional data

If you need to replace the entire behavior, use a [Preference](/docs/concepts/preferences/) instead.

## Next Steps

- [Events & Observers](/docs/concepts/events/) — for decoupled, reactive behavior
- [Preferences](/docs/concepts/preferences/) — for full implementation replacement
- [Core Package](/docs/packages/core/) — API reference for the plugin system
