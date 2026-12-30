---
title: marko/layout
description: Attribute-driven layout system where everything is a component — layouts, sections, and widgets composed via #[Component] with cross-module extensibility.
---

Everything is a component. Layouts, page sections, and widgets are composed via `#[Component]` attributes and assembled automatically per route. Cross-module injection uses the same Plugin/Preference system as the rest of Marko.

## Installation

```bash
composer require marko/layout
```

Note: You also need a view driver, [`marko/view-latte`](/docs/packages/view-latte/) or [`marko/view-twig`](/docs/packages/view-twig/).

## Usage

### Define a Layout Component

A layout component is the page root. It declares the top-level slots that other components fill:

```php title="app/theme/src/Component/DefaultLayout.php"
<?php

declare(strict_types=1);

namespace App\Theme\Component;

use Marko\Layout\Attributes\Component;

#[Component(
    template: 'catalog::layouts/default',
    slots: ['header', 'content', 'footer'],
)]
class DefaultLayout {}
```

```latte title="resources/views/layouts/default.latte"
<!doctype html>
<html>
<body>
  {slot header/}
  {slot content/}
  {slot footer/}
</body>
</html>
```

With the Twig driver, the same layout uses the `slot()` function:

```twig title="resources/views/layouts/default.twig"
<!doctype html>
<html>
<body>
  {{ slot('header') }}
  {{ slot('content') }}
  {{ slot('footer') }}
</body>
</html>
```

### Attach a Layout to a Controller

```php title="app/catalog/src/Controller/ProductController.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Controller;

use App\Theme\Component\DefaultLayout;
use Marko\Layout\Attributes\Layout;
use Marko\Routing\Attributes\Get;

#[Layout(component: DefaultLayout::class)]
class ProductController
{
    #[Get('/products/{id}')]
    public function show(int $id): void
    {
        // Side effects only — data comes from component data() methods
    }
}
```

### Add Page Components

Components declare which slot they render into and which routes they appear on:

```php title="app/catalog/src/Component/ProductContent.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Component;

use Marko\Layout\Attributes\Component;

#[Component(
    template: 'catalog::components/product-content',
    handle: 'products_*',
    slot: 'content',   // matches all products_* routes
)]
class ProductContent
{
    public function data(int $id): array
    {
        return ['productId' => $id];
    }
}
```

Route parameters are injected into `data()` by name automatically.

### Nested Slots

Components can define their own sub-slots for deeper composition:

```php title="app/catalog/src/Component/ProductTabs.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Component;

use Marko\Layout\Attributes\Component;

#[Component(
    template: 'catalog::components/tabs',
    handle: 'products_product_show',
    slot: 'content',
    slots: ['tab.details', 'tab.reviews'],
    sortOrder: 10,
)]
class ProductTabs {}
```

`sortOrder` places the tabs after `ProductContent`. Two components in one slot with the same `sortOrder` (default `0`) and no `before` or `after` throw an `AmbiguousSortOrderException`.

Child components target these sub-slots using dot-notation:

```php title="app/catalog/src/Component/ReviewsTab.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Component;

use Marko\Layout\Attributes\Component;

#[Component(
    template: 'catalog::components/reviews',
    handle: 'products_product_show',
    slot: 'tab.reviews',
)]
class ReviewsTab {}
```

Give a child component a handle that matches only pages where its parent appears. On a page whose layout and components do not define its slot, it throws a `SlotNotFoundException`.

Sub-slot placeholders carry a random per-render nonce, so user text that merely looks like `{slot name}{/slot}` is never replaced with sub-slot HTML. Component templates receive the nonce in the reserved variable `markoSlotNonce`.

A component that renders a sub-slot it did not list in its `slots` throws a `SlotNotFoundException` naming the component and the sub-slot. Declare the sub-slot on the component, or remove it from the template.

A slot tag inside a partial that is included without the parent's variables does not get the nonce, so its sub-slot is not filled. This applies to Twig `include ... only` and `include(..., {}, false)`, and to a Latte include that does not pass the variables through. Pass `markoSlotNonce` to the partial explicitly. Plain includes work.

### Cross-Module Injection

Any module can modify the component collection via an `#[After]` plugin on `ComponentCollectorInterface::collect()`:

```php title="app/catalog/src/Plugin/CustomizeLayoutPlugin.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Plugin;

use App\Catalog\Component\MyComponent;
use App\Catalog\Component\OtherComponent;
use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Plugin;
use Marko\Layout\ComponentCollection;
use Marko\Layout\ComponentCollectorInterface;

#[Plugin(target: ComponentCollectorInterface::class)]
class CustomizeLayoutPlugin
{
    #[After]
    public function collect(ComponentCollection $result): ComponentCollection
    {
        $result->remove(OtherComponent::class);
        $result->move(MyComponent::class, 'sidebar', 5);

        return $result;
    }
}
```

The collection holds only the components that match the current page. `remove()`, `move()` and `get()` throw a `ComponentNotFoundException` for a component that is not in it.

### Handle Matching

Handles control which pages a component appears on:

| Handle value | Matches |
|---|---|
| `'default'` | Every page |
| `'products_*'` | All routes whose handle starts with `products_` |
| `'products_product_show'` | Only `ProductController::show` (exact match) |
| `[ProductController::class, 'show']` | Resolved to the exact handle |

A handle such as `[ReportController::class, 'show']` whose class does not exist throws a `LayoutException`.

### Missing Classes

Code that names a class which is not there is an error. A `#[Component]` whose class, parent class or argument names a class that does not exist throws a `LayoutException`. The component is not left out. The exception names the component and the missing class. Install the package that provides the class, or fix the name.

### LayoutMiddleware

`marko/layout` registers `LayoutMiddleware` as global middleware, so there is nothing to wire up. When a controller has a `#[Layout]` attribute, it delegates rendering to `LayoutProcessor` automatically.

`LayoutMiddleware` is marked [`#[RunsInnermost]`](/docs/packages/routing/#innermost-global-middleware): unlike other global middleware, it runs **after** every route middleware, directly around the controller action. That has two consequences:

- **Denied requests never render a layout.** Route middleware such as authentication, `#[Can]` or a rate limiter answers before `LayoutMiddleware` runs. And `LayoutMiddleware` only replaces a **successful** controller result (a 2xx response without a `Location` header) with the rendered layout; any other result --- a 404 thrown by the controller, a redirect it returns --- passes through untouched.
- **Headers and cookies survive.** Route middleware wraps the rendered layout response, so a `Set-Cookie`, a `Cache-Control` or any custom header it adds on the way out reaches the client. Headers and cookies the controller put on its own response are copied onto the layout response too. Where both set the same header or cookie, the layout's wins, and `Content-Type` and `Content-Length` always describe the rendered layout.

```php title="app/web/src/Http/Middleware/NoStoreMiddleware.php"
<?php

declare(strict_types=1);

namespace App\Web\Http\Middleware;

use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Routing\Middleware\MiddlewareInterface;

class NoStoreMiddleware implements MiddlewareInterface
{
    public function handle(
        Request $request,
        callable $next,
    ): Response {
        // $next() returns the rendered layout for a #[Layout] route.
        return $next($request)->withHeader('Cache-Control', 'no-store');
    }
}
```

Global middleware (sessions, security headers, page cache) still wraps everything, including the layout. `CsrfMiddleware` from [`marko/security`](/docs/packages/security/) is also `#[RunsInnermost]`: it runs after your route middleware but still wraps the layout.

## Customization

Override any component via [Preferences](/docs/packages/core/) to swap implementations without modifying vendor code. A layout or component template can be overridden like any other, as described in [Template Search Order](/docs/packages/view/#template-search-order).

## API Reference

```php
// Attributes
#[Component(
    template: string,
    handle: string|array,
    slot: ?string,
    slots: array,
    sortOrder: int,
    before: ?string,
    after: ?string,
)]
#[Layout(component: string)]

// ComponentCollection
$componentCollection->add(ComponentDefinition $definition): void
$componentCollection->remove(string $className): void
$componentCollection->get(string $className): ComponentDefinition
$componentCollection->move(string $className, string $newSlot, ?int $newSortOrder = null): void
$componentCollection->forSlot(string $slot): array
$componentCollection->count(): int

// LayoutProcessor
$processor->process(string $controllerClass, string $action, string $routePath, array $routeParameters, Request $request): Response
```
