---
title: marko/admin-panel
description: Server-rendered admin panel UI — provides login, dashboard, and permission-filtered sidebar navigation out of the box.
---

Server-rendered admin panel UI --- provides login, dashboard, and permission-filtered sidebar navigation out of the box. Admin Panel delivers the server-rendered HTML interface for the admin area. It includes a login/logout flow, a dashboard that displays registered admin sections, and a menu builder that filters navigation items by the current user's permissions. Templates are rendered via `ViewInterface` using the `admin-panel::` namespace. The dashboard is protected by `AdminAuthMiddleware`; the login and logout routes are not.

## Installation

```bash
composer require marko/admin-panel
```

Requires [`marko/admin`](/docs/packages/admin/), [`marko/admin-auth`](/docs/packages/admin-auth/), [`marko/security`](/docs/packages/security/), [`marko/ratelimiter`](/docs/packages/ratelimiter/), a database driver (for admin users), a session driver, a cache driver (for login throttling), a view driver, and a template sibling package. [`marko/cache-file`](/docs/packages/cache-file/) and [`marko/cache-redis`](/docs/packages/cache-redis/) sign cached values, so they need `ENCRYPTION_KEY` set: run [`marko encryption:key --write`](/docs/packages/encryption/#generating-a-key). They need no encryption driver. Install [`marko/admin-panel-latte`](/docs/packages/admin-panel-latte/) with [`marko/view-latte`](/docs/packages/view-latte/), or [`marko/admin-panel-twig`](/docs/packages/admin-panel-twig/) with [`marko/view-twig`](/docs/packages/view-twig/).

## Usage

### Built-in Routes

The panel registers these routes automatically, under the `admin.route_prefix` from [marko/admin](/docs/packages/admin/#admin-configuration) (`/admin` by default):

| Method | Path | Description |
|--------|------|-------------|
| GET | `{prefix}/login` | Login form |
| POST | `{prefix}/login` | Authenticate (requires valid CSRF token) |
| POST | `{prefix}/logout` | Logout (requires valid CSRF token) |
| GET | `{prefix}` | Dashboard (requires auth; shows the widgets and lists the sections the admin user can access) |

After a login, the admin returns to the page they asked for, remembered by [`AdminAuthMiddleware`](/docs/packages/admin-auth/#protecting-admin-routes), or to the dashboard when none was remembered. A failed login keeps the remembered page. The redirects between these routes and the login form's action use the same prefix. The login templates have no default for `loginUrl`: code that renders `admin-panel::auth/login` itself must pass it.

The logout `POST` route is protected by the global `CsrfMiddleware` that [`marko/security`](/docs/packages/security/) registers. The login `POST` route lists `RouteCsrfMiddleware` ahead of its rate limiter instead, so a forged cross-site login is rejected before it uses up an attempt. The login form receives a CSRF token via the `csrfToken` template variable; the template must include it as a hidden field named `_token`. Requests without a valid token are rejected before authentication logic runs.

With [`marko/forms`](/docs/packages/forms/) installed and [`forms.csrf_expired.redirect`](/docs/packages/forms/#configuration) on, a login form that was open too long sends the admin back to the login page with the message "Your session expired. Please try again." instead of a bare `419`. A post without a same-origin `Referer` goes to `forms.fallback_redirect` instead. A login template of your own has to print the `_token` error itself.

Login is throttled in two layers. The admin guard is a `SessionGuard`, so [login throttling](/docs/packages/authentication/#login-throttling) locks out an email for a client after repeated failures. A locked-out attempt re-renders the login form with an error, status `429` and a `Retry-After` header. On top of that, `#[RateLimit(maxAttempts: 10, decaySeconds: 60, name: 'admin-login')]` with [`RateLimitMiddleware`](/docs/packages/ratelimiter/) caps login `POST`s per client IP across all emails. Both need a cache driver.

Login and logout run on the [admin guard](/docs/packages/admin-auth/#the-admin-guard) (`admin-auth.guard`), which authenticates against `AdminUserProvider`. A frontend user can't sign in here, and an admin login is separate from any frontend session.

### Building the Sidebar Menu

`AdminMenuBuilderInterface` produces a navigation structure filtered by the user's permissions:

```php title="app/admin/src/Service/LayoutHelper.php"
<?php

declare(strict_types=1);

namespace App\Admin\Service;

use Marko\AdminPanel\Menu\AdminMenuBuilderInterface;
use Marko\AdminAuth\Entity\AdminUserInterface;

readonly class LayoutHelper
{
    public function __construct(
        private AdminMenuBuilderInterface $adminMenuBuilder,
    ) {}

    public function getSidebar(
        AdminUserInterface $user,
        string $currentPath,
    ): array {
        return $this->adminMenuBuilder->build($user, $currentPath);
        // Returns: [
        //   ['section' => ..., 'items' => [...], 'active' => true, 'activeItemId' => 'products'],
        //   ['section' => ..., 'items' => [...], 'active' => false, 'activeItemId' => null],
        // ]
    }
}
```

Each entry includes:

- `section` --- the `AdminSectionInterface` instance
- `items` --- filtered and sorted `MenuItemInterface` array
- `active` --- whether this section contains the current page
- `activeItemId` --- the ID of the active menu item, or null

The dashboard (`GET {prefix}`) passes the sidebar's items to its template itself. A page of your own that extends `admin-panel::layout/base` must pass `menuItems` itself, as one flat list of the items from every section:

```php
'menuItems' => array_merge(...array_column($menu, 'items')),
```

See [Step 9 of the admin panel tutorial](/docs/tutorials/build-an-admin-panel/#step-9-build-the-admin-dashboard) for a full example.

### Flash Messages

The layout shows [flash messages](/docs/packages/session/#flash-messages) above the page content, one box for each message. The dashboard passes the messages of the session to its template. A page of your own that extends `admin-panel::layout/base` must pass `flashMessages` itself, from the injected `SessionInterface`:

```php title="app/admin/src/Controller/PostController.php"
return $this->view->render('admin::post/index', [
    'posts' => $this->postRepository->findAll(),
    'flashMessages' => $this->session->flash()->all(),
]);
```

`all()` also removes the messages from the session, so each one shows once. Set a message before a redirect with [`MessageResponderInterface`](/docs/packages/session/#answering-with-a-message):

```php
return $this->messageResponder->success('Post saved.', redirectTo: 'admin.posts.index');
```

Each box has the classes `flash-message` and `flash-<type>`, such as `flash-success`, for your own styles.

### Dashboard Sections

Get sections the user can access for the dashboard overview:

```php
$sections = $this->adminMenuBuilder->buildDashboardSections($user);
// Returns AdminSectionInterface[] with at least one accessible menu item
```

### Dashboard Widgets

The dashboard shows every `#[DashboardWidget]` class that [marko/admin](/docs/packages/admin/#creating-dashboard-widgets) discovers, with no setup. For each request, `DashboardWidgetRenderer` goes through the widgets in their order and does the following:

- It skips a widget the user may not see, using the same rule as the sidebar menu: an empty `permission` is visible to every admin user, otherwise the user needs the permission (wildcards included). A widget a user may not see is never built, so none of its code runs for that user.
- It builds the widget through the container and calls `render()`.
- It wraps the result in a `RenderedDashboardWidget`.

The dashboard template receives the result as `widgets`, a list of `RenderedDashboardWidget` objects (empty when there are none or the user is not an admin user), next to `sections`, `menuItems`, `flashMessages`, `currentUser` and `pageTitle`:

| Property | Type | Description |
|----------|------|-------------|
| `id` | `string` | The widget id from `#[DashboardWidget]` |
| `label` | `string` | The widget label from `#[DashboardWidget]` |
| `html` | `string` | The widget's HTML, always printable, also when the widget failed |

A template that overrides the dashboard prints them itself. The label is escaped and the HTML is not, because a widget escapes its own output:

```latte title="app/admin-panel/resources/views/dashboard/index.latte"
{foreach $widgets as $widget}
    <div class="admin-widget">
        <h2>{$widget->label}</h2>
        {$widget->html|noescape}
    </div>
{/foreach}
```

```twig title="app/admin-panel/resources/views/dashboard/index.twig"
{% for widget in widgets %}
    <div class="admin-widget">
        <h2>{{ widget.label }}</h2>
        {{ widget.html|raw }}
    </div>
{% endfor %}
```

If you override the dashboard template and don't print `widgets`, no widget shows.

#### When a Widget Fails

One failing widget does not take the dashboard down, except in development:

- **Development.** When `AppEnvironment::isDevelopment()` is true, the exception is rethrown so you see the error.
- **Everywhere else.** Production, `testing` and an unset `APP_ENV` included, the widget's `html` becomes `<p class="widget-error">This widget could not be loaded</p>`, and the other widgets still render.

The failure is logged at the error level, with the widget id in the context. The message names the widget id, the exception class, its message, and the file and line where it was thrown. For a widget that fails to build, that is the original exception, not the `AdminException` that wraps it. It carries no stack trace, because call arguments can hold secrets. The message goes to the application's `LoggerInterface` when [marko/log](/docs/packages/log/) and a log handler are installed. If no logger is available, or the logger itself throws, the message goes to PHP's `error_log()`, so logging never takes the dashboard down.

### Template Overrides

Admin panel templates live under the `admin-panel::` namespace. Override them from a module that supplies templates for the panel: either name it `admin-panel` (such as `app/admin-panel`), or set `"templates_for": "marko/admin-panel"` under `extra.marko` in its `composer.json`. Its `resources/views/` directory then holds templates with the same path:

```
app/admin-panel/
  composer.json          # "name": "app/admin-panel", "extra": {"marko": {"module": true}}
  resources/
    views/
      dashboard/
        index.latte      # Overrides the default dashboard
```

Both ways are searched by the [template search order](/docs/packages/view/#template-search-order). An override that extends the original must name the package that holds the file: `marko/admin-panel-latte::layout/base` or `marko/admin-panel-twig::layout/base`. `marko/admin-panel` ships no templates, so `marko/admin-panel::layout/base` from a `templates_for` module would extend itself.

### Configuration

`config/admin-panel.php` sets the browser title of the dashboard. `DashboardController` passes it to the template as `pageTitle`:

```php title="config/admin-panel.php"
<?php

declare(strict_types=1);

return [
    'page_title' => 'Marko Admin',
];
```

## Customization

Replace the menu builder via Preferences to customize navigation behavior:

```php title="app/admin/src/Menu/CustomMenuBuilder.php"
<?php

declare(strict_types=1);

namespace App\Admin\Menu;

use Marko\Core\Attributes\Preference;
use Marko\AdminPanel\Menu\AdminMenuBuilder;
use Marko\AdminAuth\Entity\AdminUserInterface;

#[Preference(replaces: AdminMenuBuilder::class)]
class CustomMenuBuilder extends AdminMenuBuilder
{
    public function build(
        AdminUserInterface $user,
        string $currentPath = '',
    ): array {
        $menu = parent::build($user, $currentPath);
        // Add custom sections or reorder
        return $menu;
    }
}
```

## API Reference

### AdminMenuBuilderInterface

```php
<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Menu;

use Marko\AdminAuth\Entity\AdminUserInterface;

interface AdminMenuBuilderInterface
{
    public function build(
        AdminUserInterface $user,
        string $currentPath = '',
    ): array;
    public function buildDashboardSections(AdminUserInterface $user): array;
}
```

### LoginController Routes

```php
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\RoutePrefix;

#[RoutePrefix(config: 'admin.route_prefix')]    // the class's routes sit under the configured prefix
#[Get(path: '/login')]                          // showLoginForm
#[Post(path: '/login')]                         // authenticate: CSRF required (RouteCsrfMiddleware)
#[Middleware([RouteCsrfMiddleware::class, RateLimitMiddleware::class])] // token checked first, then 10 login POSTs per minute per client IP
#[WithoutMiddleware(CsrfMiddleware::class)]      // the global check is replaced, not doubled
#[RateLimit(maxAttempts: 10, decaySeconds: 60, name: 'admin-login')]
#[Post(path: '/logout')]                        // logout: CSRF required (global CsrfMiddleware)
```

### DashboardController Routes

```php
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;

#[RoutePrefix(config: 'admin.route_prefix')]
#[Get(path: '/')]                          // index
#[Middleware(AdminAuthMiddleware::class)]   // requires auth
```

`DashboardController` takes `ViewInterface`, `AdminMenuBuilderInterface`, `AdminGuardResolver`, `AdminPanelConfigInterface` and, last, `DashboardWidgetRenderer`. It is not a `readonly` class, so an app can extend it. A subclass with its own constructor passes all five to `parent::__construct()`.

### DashboardWidgetRenderer

```php
public function render(AdminUserInterface $user): array; // list<RenderedDashboardWidget>
```

### AdminPanelConfigInterface

```php
<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Config;

interface AdminPanelConfigInterface
{
    public function getPageTitle(): string;
}
```
