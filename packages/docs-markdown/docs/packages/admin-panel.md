---
title: marko/admin-panel
description: Server-rendered admin panel UI — provides login, dashboard, and permission-filtered sidebar navigation out of the box.
---

Server-rendered admin panel UI --- provides login, dashboard, and permission-filtered sidebar navigation out of the box. Admin Panel delivers the server-rendered HTML interface for the admin area. It includes a login/logout flow, a dashboard that displays registered admin sections, and a menu builder that filters navigation items by the current user's permissions. Templates are rendered via `ViewInterface` using the `admin-panel::` namespace. The dashboard is protected by `AdminAuthMiddleware`; the login and logout routes are not.

## Installation

```bash
composer require marko/admin-panel
```

Requires [`marko/admin`](/docs/packages/admin/), [`marko/admin-auth`](/docs/packages/admin-auth/), [`marko/security`](/docs/packages/security/), [`marko/ratelimiter`](/docs/packages/ratelimiter/), a database driver (for admin users), a session driver, an encryption driver with `ENCRYPTION_KEY` set (for CSRF tokens), a cache driver (for login throttling), a view driver, and a template sibling package. Install [`marko/admin-panel-latte`](/docs/packages/admin-panel-latte/) with [`marko/view-latte`](/docs/packages/view-latte/), or [`marko/admin-panel-twig`](/docs/packages/admin-panel-twig/) with [`marko/view-twig`](/docs/packages/view-twig/).

## Usage

### Built-in Routes

The panel registers these routes automatically:

| Method | Path | Description |
|--------|------|-------------|
| GET | `/admin/login` | Login form |
| POST | `/admin/login` | Authenticate (requires valid CSRF token) |
| POST | `/admin/logout` | Logout (requires valid CSRF token) |
| GET | `/admin` | Dashboard (requires auth; lists only the sections the admin user can access) |

The logout `POST` route is protected by the global `CsrfMiddleware` that [`marko/security`](/docs/packages/security/) registers. The login `POST` route lists `RouteCsrfMiddleware` ahead of its rate limiter instead, so a forged cross-site login is rejected before it uses up an attempt. The login form receives a CSRF token via the `csrfToken` template variable; the template must include it as a hidden field named `_token`. Requests without a valid token are rejected before authentication logic runs.

Login is throttled in two layers. The admin guard is a `SessionGuard`, so [login throttling](/docs/packages/authentication/#login-throttling) locks out an email for a client after repeated failures. A locked-out attempt re-renders the login form with an error, status `429` and a `Retry-After` header. On top of that, `#[RateLimit(maxAttempts: 10, decaySeconds: 60, name: 'admin-login')]` with [`RateLimitMiddleware`](/docs/packages/ratelimiter/) caps login `POST`s per client IP across all emails. Both need a cache driver.

Login and logout run on the [admin guard](/docs/packages/admin-auth/#the-admin-guard) (`admin-auth.guard`), which authenticates against `AdminUserProvider`. A frontend user can't sign in here, and an admin login is separate from any frontend session.

### Building the Sidebar Menu

`AdminMenuBuilderInterface` produces a navigation structure filtered by the user's permissions:

```php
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

The dashboard (`GET /admin`) passes the sidebar's items to its template itself. A page of your own that extends `admin-panel::layout/base` must pass `menuItems` itself, as one flat list of the items from every section:

```php
'menuItems' => array_merge(...array_column($menu, 'items')),
```

See [Step 9 of the admin panel tutorial](/docs/tutorials/build-an-admin-panel/#step-9-build-the-admin-dashboard) for a full example.

### Dashboard Sections

Get sections the user can access for the dashboard overview:

```php
$sections = $this->adminMenuBuilder->buildDashboardSections($user);
// Returns AdminSectionInterface[] with at least one accessible menu item
```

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
return [
    'page_title' => 'Marko Admin',
];
```

## Customization

Replace the menu builder via Preferences to customize navigation behavior:

```php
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

#[Get(path: '/admin/login')]                    // showLoginForm
#[Post(path: '/admin/login')]                   // authenticate: CSRF required (RouteCsrfMiddleware)
#[Middleware([RouteCsrfMiddleware::class, RateLimitMiddleware::class])] // token checked first, then 10 login POSTs per minute per client IP
#[WithoutMiddleware(CsrfMiddleware::class)]      // the global check is replaced, not doubled
#[RateLimit(maxAttempts: 10, decaySeconds: 60, name: 'admin-login')]
#[Post(path: '/admin/logout')]                  // logout: CSRF required (global CsrfMiddleware)
```

### DashboardController Routes

```php
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;

#[Get(path: '/admin')]                     // index
#[Middleware(AdminAuthMiddleware::class)]   // requires auth
```

### AdminPanelConfigInterface

```php
interface AdminPanelConfigInterface
{
    public function getPageTitle(): string;
}
```
