---
title: marko/admin
description: Admin contracts and section registry -- defines the structure for admin sections, menu items, and dashboard widgets so any module can contribute to the admin panel.
---

Admin contracts and section registry --- defines the structure for admin sections, menu items, and dashboard widgets so any module can contribute to the admin panel. Modules declare admin sections with `#[AdminSection]` attributes, each containing menu items with permission-based visibility. At boot the package finds every `#[AdminSection]` class and registers it in the shared `AdminSectionRegistry`, which serves the sections sorted by priority. This is an interface/contracts package --- install `marko/admin-panel` or `marko/admin-api` for the actual admin UI.

## Installation

```bash
composer require marko/admin
```

## Usage

### Registering an Admin Section

Create a class that implements `AdminSectionInterface` and mark it with `#[AdminSection]`:

```php title="app/catalog/src/Admin/CatalogSection.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Admin;

use Marko\Admin\Attributes\AdminSection;
use Marko\Admin\Config\AdminConfigInterface;
use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\Contracts\MenuItemInterface;
use Marko\Admin\MenuItem;

#[AdminSection(
    id: 'catalog',
    label: 'Catalog',
    icon: 'box',
    sortOrder: 20,
)]
class CatalogSection implements AdminSectionInterface
{
    public function __construct(
        private readonly AdminConfigInterface $adminConfig,
    ) {}

    public function getId(): string
    {
        return 'catalog';
    }

    public function getLabel(): string
    {
        return 'Catalog';
    }

    public function getIcon(): string
    {
        return 'box';
    }

    public function getSortOrder(): int
    {
        return 20;
    }

    /**
     * @return array<MenuItemInterface>
     */
    public function getMenuItems(): array
    {
        return [
            new MenuItem(
                'products',
                'Products',
                $this->adminConfig->getRoutePrefix() . '/catalog/products',
                'package',
                10,
                'catalog.products.view',
            ),
            new MenuItem(
                'categories',
                'Categories',
                $this->adminConfig->getRoutePrefix() . '/catalog/categories',
                'folder',
                20,
                'catalog.categories.view',
            ),
        ];
    }
}
```

### How Sections Are Discovered

You don't register a section yourself. Put the class anywhere under a module's `src/` directory (in `vendor/`, `modules/` or `app/`), and marko/admin's boot callback finds it:

1. Every enabled module's `src/` is scanned for classes marked with `#[AdminSection]`. Every class in a file is checked, and the attribute is found however it's written: imported, fully qualified (`#[\Marko\Admin\Attributes\AdminSection(...)]`), under an alias, or grouped with other attributes.
2. Each class is parsed into an `AdminSectionDefinition`.
3. Each definition is registered in `AdminSectionRegistryInterface` with `registerDefinition()`. Nothing is built yet.

A section is built through the container the first time `get()` or `all()` needs it, so it can inject dependencies in its constructor, including repositories that read the database. Boot never runs a section's constructor, so requests that don't use the admin, and CLI commands such as `db:migrate` and `discovery:cache`, don't depend on your sections' services. Once built, a section is kept for the rest of the process: once per request under PHP-FPM, and once per worker under a long-running server such as RoadRunner. A section must not keep request or user data in its properties.

Boot fails loudly with an `AdminException` when:

- two classes declare the same section id (the message names both classes). A section you also register by hand with `register()` fails the same way, so remove the manual call.
- a class marked with `#[AdminSection]` does not implement `AdminSectionInterface`.
- the discovery cache names a section class that no longer exists.

These checks read the class, not an instance. The checks that need an instance run when the section is first built, and fail the `get()` or `all()` call that built it:

- the constructor (or one of its dependencies) throws. The `AdminException` names the section id and class, and keeps the original exception as its previous exception. A failed build is not kept, so the next call tries again.
- `getId()` returns something other than the `#[AdminSection]` id.

In production, `marko discovery:cache` stores the section list in the discovery cache under `admin_sections`, so a cached boot registers sections and their permissions without scanning or reflection. After adding or changing an `#[AdminSection]` or `#[AdminPermission]` class, recompile the cache with `marko discovery:cache`. If the cache names a class that no longer exists, boot fails and tells you to recompile.

### Declaring Permissions

Use `#[AdminPermission]` to declare permissions that your section requires. The attribute is repeatable, so you can stack multiple permissions on a single class:

```php title="app/catalog/src/Admin/CatalogSection.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Admin;

use Marko\Admin\Attributes\AdminPermission;
use Marko\Admin\Attributes\AdminSection;
use Marko\Admin\Contracts\AdminSectionInterface;

#[AdminSection(id: 'catalog', label: 'Catalog')]
#[AdminPermission(id: 'catalog.products.view', label: 'View Products')]
#[AdminPermission(id: 'catalog.products.edit', label: 'Edit Products')]
class CatalogSection implements AdminSectionInterface
{
    // ...
}
```

marko/admin only reads these attributes; permissions belong to [marko/admin-auth](/docs/packages/admin-auth/). When marko/admin-auth is installed, its boot callback registers each `#[AdminPermission]` in `PermissionRegistryInterface`, with the first segment of the key as the group. Run `marko admin-auth:permissions:sync` to write them to the database.

### Querying Sections

`AdminSectionRegistryInterface` is a shared singleton, so every class that injects it sees the sections registered at boot. Inject it to access all registered sections. `all()` builds every section that isn't built yet and sorts them by `getSortOrder()`. `get()` builds only the section you ask for:

```php title="app/admin/src/Service/NavigationBuilder.php"
<?php

declare(strict_types=1);

namespace App\Admin\Service;

use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\Contracts\AdminSectionRegistryInterface;

readonly class NavigationBuilder
{
    public function __construct(
        private AdminSectionRegistryInterface $adminSectionRegistry,
    ) {}

    public function buildMenu(): array
    {
        $sections = $this->adminSectionRegistry->all(); // sorted by sortOrder

        return array_map(
            fn (AdminSectionInterface $section) => [
                'label' => $section->getLabel(),
                'items' => $section->getMenuItems(),
            ],
            $sections,
        );
    }
}
```

### Creating Dashboard Widgets

Create a class that implements `DashboardWidgetInterface` and mark it with `#[DashboardWidget]`. Put it anywhere under a module's `src/` directory and it appears on the admin dashboard by itself, with no registration:

```php title="app/shop/src/Admin/RecentOrdersWidget.php"
<?php

declare(strict_types=1);

namespace App\Shop\Admin;

use Marko\Admin\Attributes\DashboardWidget;
use Marko\Admin\Contracts\DashboardWidgetInterface;
use Marko\View\ViewInterface;

#[DashboardWidget(
    id: 'recent-orders',
    label: 'Recent Orders',
    permission: 'orders.view',
    sortOrder: 10,
)]
readonly class RecentOrdersWidget implements DashboardWidgetInterface
{
    public function __construct(
        private ViewInterface $view,
    ) {}

    public function render(): string
    {
        return $this->view->renderToString('shop::widget/recent-orders', [
            'orders' => [], // Fetch recent orders from your repository
        ]);
    }
}
```

The attribute carries the widget's id, label, permission and sort order, so the interface has only `render()`. [marko/admin-panel](/docs/packages/admin-panel/) prints the label above the widget's HTML, so the widget doesn't print its own heading.

- **Escaping.** The dashboard prints the string from `render()` unescaped, so the widget escapes its own output. Rendering a template through `ViewInterface::renderToString()` does this for you, because the template engine escapes values.
- **Permission.** `permission` is optional. An empty permission shows the widget to every admin user. Otherwise only users who have the permission (wildcards such as `orders.*` included) see it, and the widget is not even built for the others. The permission must exist: with [marko/admin-auth](/docs/packages/admin-auth/#widget-permissions) installed, a live boot fails when a widget names a permission that nobody registered.
- **Order.** Widgets are ordered by `sortOrder`, lowest first, then by discovery order: module load order, then the order the filesystem lists the files, which is not sorted. Two widgets in one module need different `sortOrder` values for a fixed order.
- **Dependencies.** A widget is built through the container each time the dashboard needs it, so it can inject services in its constructor. Nothing is kept between calls, so a widget can show per-request data, even in a long-running worker.
- **Cache.** In production, `marko discovery:cache` stores the widget list. Run it again after adding or changing a widget, or the cached boot does not know about it.

Boot and `marko discovery:cache` fail loudly with an `AdminException` when two classes declare the same widget id, or when a class marked with `#[DashboardWidget]` does not implement `DashboardWidgetInterface`. The registry checks the class itself only when it builds a widget, so a cached boot loads no widget class. When the discovery cache names a class that no longer exists, or a widget's constructor throws, the failure comes when the dashboard asks for that widget. See [marko/admin-panel](/docs/packages/admin-panel/#dashboard-widgets) for how the dashboard handles it.

### Admin Configuration

The `AdminConfigInterface` provides access to admin panel settings such as the route prefix and display name. It reads from [marko/config](/docs/packages/config/) under the `admin` namespace:

```php title="config/admin.php"
<?php

declare(strict_types=1);

return [
    'route_prefix' => '/admin',
    'name' => 'My Admin Panel',
];
```

```php title="app/admin/src/Service/AdminRouter.php"
<?php

declare(strict_types=1);

namespace App\Admin\Service;

use Marko\Admin\Config\AdminConfigInterface;

readonly class AdminRouter
{
    public function __construct(
        private AdminConfigInterface $adminConfig,
    ) {}

    public function getBaseUrl(): string
    {
        return $this->adminConfig->getRoutePrefix(); // e.g. '/admin'
    }

    public function getPanelName(): string
    {
        return $this->adminConfig->getName(); // e.g. 'My Admin Panel'
    }
}
```

`route_prefix` moves the whole admin area: the login, logout, dashboard and API routes, the redirects between them, and the login form's action. Change the value and all of them follow.

The framework does not rewrite your own URLs. Your admin code follows the prefix in three ways:

- **Controllers.** Put `#[RoutePrefix(config: 'admin.route_prefix')]` on the class and write short paths on the routes:

```php title="app/catalog/src/Controller/ProductController.php"
<?php

declare(strict_types=1);

namespace App\Catalog\Controller;

use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Http\Response;

#[RoutePrefix(config: 'admin.route_prefix')]
class ProductController
{
    #[Get('/catalog/products')]
    public function index(): Response
    {
        // ...
    }
}
```

- **Menu URLs.** Build them from `AdminConfigInterface`. A section is built through the container, so it can inject it:

```php
use Marko\Admin\Config\AdminConfigInterface;

public function __construct(
    private readonly AdminConfigInterface $adminConfig,
) {}

// in getMenuItems():
url: $this->adminConfig->getRoutePrefix() . '/catalog/products',
```

- **Links and redirects.** Build them the same way, or from a named route.

The route prefix is checked when `AdminConfig` reads it, and again when the application boots (the `Marko\Admin\Observer\CheckRoutePrefixOnBoot` observer), so an invalid value fails the boot instead of a later request:

- A prefix without a leading `/` throws `InvalidAdminConfigException`. With `marko/admin-panel` or `marko/admin-api` installed, the router rejects it first, with a `RouteException`.
- Trailing slashes are dropped: `/admin/` reads as `/admin`.
- A prefix of only slashes, such as `/`, throws `InvalidAdminConfigException`.

The routes and the config are both cached. After changing `route_prefix`, run `marko discovery:cache` again.

## API Reference

### AdminSectionInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Admin\Contracts;

interface AdminSectionInterface
{
    public function getId(): string;
    public function getLabel(): string;
    public function getIcon(): string;
    public function getSortOrder(): int;
    public function getMenuItems(): array;
}
```

### AdminSectionRegistryInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Admin\Contracts;

use Marko\Admin\Discovery\AdminSectionDefinition;

interface AdminSectionRegistryInterface
{
    public function register(AdminSectionInterface $section): void;
    public function registerDefinition(AdminSectionDefinition $definition): void;
    public function all(): array;
    public function get(string $id): AdminSectionInterface;
}
```

`register()` takes a section you have already built. `registerDefinition()` takes an `AdminSectionDefinition` and builds the section through the container on first use; marko/admin's boot callback uses it for every `#[AdminSection]` class. Both throw `AdminException` for a duplicate section id, and `registerDefinition()` also throws when the class does not exist or does not implement `AdminSectionInterface`. `all()` throws `AdminException` when a section fails to build. `get()` throws `AdminSectionNotFoundException`, a subclass of `AdminException`, for an unknown id, and `AdminException` when the section fails to build. A custom registry does the same.

`AdminSectionRegistry`, the default implementation, takes `ContainerInterface` in its constructor to build sections.

### MenuItemInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Admin\Contracts;

interface MenuItemInterface
{
    public function getId(): string;
    public function getLabel(): string;
    public function getUrl(): string;
    public function getIcon(): string;
    public function getSortOrder(): int;
    public function getPermission(): string;
}
```

A concrete `MenuItem` class is provided with all properties accepted as constructor parameters. The `icon`, `sortOrder`, and `permission` parameters are optional (defaulting to `''`, `0`, and `''` respectively).

`MenuItem` implements `JsonSerializable`. In JSON it has the keys `id`, `label`, `url`, `icon`, `sort_order` and `permission`, the same as the menu items of the admin API. Its properties are private, so your own `MenuItemInterface` class needs `JsonSerializable` too when it goes into JSON, for example into an Inertia prop or `Response::json()`. Without it, [encoding throws](/docs/packages/core/#objects-that-cannot-be-written).

### DashboardWidgetInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Admin\Contracts;

interface DashboardWidgetInterface
{
    public function render(): string;
}
```

`render()` returns the widget's HTML, which the dashboard prints unescaped. The id, label, permission and sort order come from `#[DashboardWidget]`.

### DashboardWidgetRegistryInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Admin\Contracts;

use Marko\Admin\Discovery\DashboardWidgetDefinition;

interface DashboardWidgetRegistryInterface
{
    public function registerDefinition(DashboardWidgetDefinition $definition): void;
    public function definitions(): array;
    public function get(string $id): DashboardWidgetInterface;
}
```

`registerDefinition()` registers a widget without building it and throws `AdminException` for a duplicate id. `definitions()` returns every `DashboardWidgetDefinition` ordered by `sortOrder`, then registration order, and builds no widget. `get()` builds the widget through the container on every call and keeps nothing. It throws `AdminException` for an unknown id, a class that does not exist or does not implement `DashboardWidgetInterface`, or a widget that fails to build.

`DashboardWidgetRegistry`, the default implementation, is a shared singleton and takes `ContainerInterface` in its constructor. marko/admin's boot callback registers every discovered widget through `registerDefinition()`.

`DashboardWidgetDefinition` is a readonly value object with `className`, `id`, `label`, `permission` and `sortOrder`.

### AdminConfigInterface

```php
<?php

declare(strict_types=1);

namespace Marko\Admin\Config;

interface AdminConfigInterface
{
    public function getRoutePrefix(): string;
    public function getName(): string;
}
```

### Attributes

| Attribute | Target | Parameters |
|-----------|--------|------------|
| `#[AdminSection]` | Class | `id`, `label`, `icon` (optional), `sortOrder` (optional) |
| `#[AdminPermission]` | Class (repeatable) | `id`, `label` (optional) |
| `#[DashboardWidget]` | Class | `id`, `label`, `permission` (optional, defaults to `''`), `sortOrder` (optional, defaults to `0`) |

### AdminSectionDiscovery

`AdminSectionDiscovery` finds section classes and reads their metadata:

```php
public function discoverAll(array $modules): array;
public function discoverInModule(ModuleManifest $manifest): array;
public function parseAdminSectionClass(string $className): AdminSectionDefinition;
```

`discoverAll()` parses every section across the given modules, in module order, into `AdminSectionDefinition`s. Two sections with the same id throw `AdminException::duplicateSection()` naming both classes.

`discoverInModule()` returns the names of every class in the module's `src/` directory that is marked with `#[AdminSection]`. A cheap text match picks candidate files: a file must contain an attribute and mention `AdminSection`. Every class in a candidate file is then loaded and checked with reflection. A file that only mentions `#[AdminSection` in a comment, or uses a longer attribute name such as `#[AdminSectionWidget]`, is skipped. A class that really carries the attribute is always reported, even when it is invalid, so `parseAdminSectionClass()` can reject it loudly.

`parseAdminSectionClass()` turns a section class into an `AdminSectionDefinition` with its `#[AdminPermission]` entries. It checks the attribute first, then the interface.

### DiscoveredAdminSections

`DiscoveredAdminSections::all()` returns the section definitions for the current boot. On a cached boot it reads the `admin_sections` cache section; otherwise it scans the enabled modules. The work runs once and the result is kept. It is a shared singleton: marko/admin's boot callback uses it to register the sections, and marko/admin-auth's uses it to register their permissions.

### AdminSectionCacheContributor

The discovery cache contributor declared in `module.php` under `discovery`, with the key `admin_sections`. `compile()` stores each definition as plain values: class name, id, label, icon, sort order and permissions. `hydrate()` rebuilds the definitions and throws `DiscoveryCacheException` for a malformed record.

### DashboardWidgetDiscovery

`DashboardWidgetDiscovery` finds widget classes and reads their metadata, the same way `AdminSectionDiscovery` does for sections:

```php
public function discoverAll(array $modules): array;
public function discoverInModule(ModuleManifest $manifest): array;
public function parseDashboardWidgetClass(string $className): DashboardWidgetDefinition;
```

`discoverAll()` parses every widget across the given modules, in module order, into `DashboardWidgetDefinition`s. Two widgets with the same id throw `AdminException::duplicateWidget()` naming both classes. `discoverInModule()` returns the classes in a module's `src/` directory marked with `#[DashboardWidget]`, and `parseDashboardWidgetClass()` checks the attribute first, then the interface.

### DiscoveredDashboardWidgets

`DiscoveredDashboardWidgets::all()` returns the widget definitions for the current boot. On a cached boot it reads the `dashboard_widgets` cache section; otherwise it scans the enabled modules. The work runs once and the result is kept. It is a shared singleton: marko/admin's boot callback uses it to register the widgets, and marko/admin-auth uses it to check their permissions.

### DashboardWidgetCacheContributor

The discovery cache contributor declared in `module.php` under `discovery`, with the key `dashboard_widgets`. `compile()` stores each definition as plain values: class name, id, label, permission and sort order. `hydrate()` rebuilds the definitions and throws `DiscoveryCacheException` for a malformed record.

A cache compiled before this key existed has no `dashboard_widgets` section and fails the boot. Run `marko discovery:cache` again.

### Exceptions

Section and widget registry and discovery errors are thrown as `AdminException`, each with a message, context and suggestion:

| Factory | Thrown when |
|---------|-------------|
| `AdminException::duplicateSection()` | Two sections share an id, in `discoverAll()`, `register()` or `registerDefinition()`. The message names both classes |
| `AdminException::sectionIdMismatch()` | When a section is first built, its `getId()` differs from its `#[AdminSection]` id |
| `AdminException::sectionBuildFailed()` | When a section is first built, its constructor or one of its dependencies throws. The message names the section id and class |
| `AdminException::sectionClassNotFound()` | At boot, the discovery cache names a section class that no longer exists |
| `AdminException::sectionNotFound()` | `AdminSectionRegistry::get()` is called with an unknown id. It returns an `AdminSectionNotFoundException`, a subclass of `AdminException` |
| `AdminException::missingSectionAttribute()` | `parseAdminSectionClass()` is given a class that is not marked with `#[AdminSection]` |
| `AdminException::sectionMustImplementInterface()` | `parseAdminSectionClass()` is given a class marked with `#[AdminSection]` that does not implement `AdminSectionInterface`, or `registerDefinition()` is given a class (at boot, from the discovery cache) that does not |
| `AdminException::duplicateWidget()` | Two widgets share an id, in `discoverAll()` or `registerDefinition()`. The message names both classes when known |
| `AdminException::missingWidgetAttribute()` | `parseDashboardWidgetClass()` is given a class that is not marked with `#[DashboardWidget]` |
| `AdminException::widgetMustImplementInterface()` | `parseDashboardWidgetClass()` is given a class marked with `#[DashboardWidget]` that does not implement `DashboardWidgetInterface`, or `get()` builds one that does not |
| `AdminException::widgetBuildFailed()` | `get()` builds a widget and its constructor or one of its dependencies throws. The message names the widget id and class, and the original exception is the previous exception |
| `AdminException::widgetClassNotFound()` | `get()` is asked for a widget whose class no longer exists, because the discovery cache is stale |
| `AdminException::widgetNotFound()` | `DashboardWidgetRegistry::get()` is called with an unknown id |

`InvalidAdminConfigException` is thrown by `AdminConfig` when the route prefix does not start with `/`, or when it is only slashes. `getRoutePrefix()` drops trailing slashes.
