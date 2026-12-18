---
title: Build an Admin Panel
description: Create a fully-featured admin panel with authentication, roles, permissions, and CRUD operations.
---

Build a secure admin panel for managing your application's data, complete with admin user authentication, role-based permissions, navigation sections, and CRUD operations.

## What You'll Build

- An admin panel with login/logout authentication
- Role-based access control with permissions
- Admin sections with sidebar navigation
- CRUD controllers protected by middleware
- An admin API for headless access

## Prerequisites

- PHP 8.6.0+
- Composer 2.x
- PostgreSQL (or MySQL)
- A Marko project and the `marko` command (see [Installation](/docs/getting-started/installation/))

## Step 1: Install the Admin Packages

```bash
composer require marko/admin marko/admin-panel marko/admin-auth marko/admin-api \
    marko/authentication marko/authorization marko/routing marko/config \
    marko/database marko/session \
    marko/admin-panel-latte marko/view-latte \
    marko/database-pgsql marko/session-file marko/cache-file
```

The last two lines are the drivers the admin panel needs: Latte templates, a database for admin users, sessions for logins, and a cache for login throttling. For MySQL, install `marko/database-mysql` instead of `marko/database-pgsql`.

The admin stack is split into focused packages:

- `marko/admin` --- core admin abstractions (sections, menu items, config)
- `marko/admin-panel` --- web-based admin UI (login, dashboard, menu builder)
- `marko/admin-auth` --- admin user entities, roles, permissions, and middleware
- `marko/admin-api` --- JSON API endpoints for the admin panel

## Step 2: Configure the Admin Panel

If your project has no `.env` yet, copy it with `cp .env.example .env`. It must contain `APP_ENV=local`: `marko db:migrate` only generates migrations in a development environment.

Create an empty `my_app` database on your server, then add the connection settings to the end of your `.env`:

```bash title=".env"
DB_HOST=localhost
DB_PORT=5432
DB_DATABASE=my_app
DB_USERNAME=marko
DB_PASSWORD=secret
```

Marko reads the connection from `config/database.php`:

```php title="config/database.php"
<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'driver' => 'pgsql',
    'host' => Env::string('DB_HOST', 'localhost'),
    'port' => Env::int('DB_PORT', 5432, min: 1, max: 65535),
    'database' => Env::string('DB_DATABASE', 'my_app'),
    'username' => Env::string('DB_USERNAME', 'marko'),
    'password' => Env::string('DB_PASSWORD', ''),
];
```

For MySQL, set `driver` to `mysql` and `DB_PORT` to `3306`.

Create the admin configuration file:

```php title="config/admin.php"
<?php

declare(strict_types=1);

return [
    'route_prefix' => '/admin',
    'name' => 'My App Admin',
];
```

`route_prefix` moves the whole admin area: login, logout, the dashboard and the API. The code you write in this tutorial follows it too: the controllers use `#[RoutePrefix(config: 'admin.route_prefix')]`, and the menu, redirects and template links use route names, whose URLs include the prefix. To move the panel, change the value, then run `marko discovery:cache` again if you use the discovery cache. A prefix must start with `/` and name a path. Trailing slashes are dropped, and `/` is rejected at boot.

Set the title the dashboard shows in the browser tab:

```php title="config/admin-panel.php"
<?php

declare(strict_types=1);

return [
    'page_title' => 'My App Admin',
];
```

The file cache signs its files with your application's encryption key. Generate one and write it to `.env`:

```bash
marko encryption:key --write
```

## Step 3: Configure Admin Authentication

Set the guard the admin area authenticates with:

```php title="config/admin-auth.php"
<?php

declare(strict_types=1);

return [
    'guard' => 'admin',
];
```

`marko/admin-auth` adds the `admin` guard to the authentication config itself: a session guard whose `admins` provider is `AdminUserProvider`. It is separate from your frontend guard, with its own session key, so admins and frontend users never share a login. You don't need to configure it. See [The Admin Guard](/docs/packages/admin-auth/#the-admin-guard).

## Step 4: Set Up the Database Schema

The admin auth system uses entity classes with `#[Table]`, `#[Column]`, and `#[Index]` attributes to define the database schema. These entities are provided by `marko/admin-auth` --- you do not need to create them yourself. Here is what they look like:

The `AdminUser` entity maps to the `admin_users` table:

```php title="packages/admin-auth/src/Entity/AdminUser.php"
<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Entity;

use DateTimeImmutable;
use Marko\AdminAuth\PermissionPattern;
use Marko\Core\Attributes\Hidden;
use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('admin_users')]
class AdminUser extends Entity implements AdminUserInterface
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column(unique: true)]
    public string $email;

    #[Column]
    #[Hidden]
    public string $password;

    #[Column]
    public string $name;

    #[Column]
    #[Hidden]
    public ?string $rememberToken = null;

    #[Column(type: 'datetime')]
    public ?DateTimeImmutable $rememberTokenExpiresAt = null;

    #[Column(default: '1')]
    public string $isActive = '1';

    #[Column]
    public ?string $createdAt = null;

    #[Column]
    public ?string $updatedAt = null;

    // ... authentication and role/permission methods
}
```

`#[Hidden]` keeps the password and the remember token out of JSON.

The `Role`, `Permission`, and `RolePermission` entities follow the same pattern:

```php title="packages/admin-auth/src/Entity/Role.php"
<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('roles')]
class Role extends Entity implements RoleInterface
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $name;

    #[Column(unique: true)]
    public string $slug;

    #[Column(type: 'TEXT')]
    public ?string $description = null;

    #[Column(default: '0')]
    public string $isSuperAdmin = '0';

    #[Column]
    public ?string $createdAt = null;

    #[Column]
    public ?string $updatedAt = null;

    // ...
}
```

The `RolePermission` pivot entity uses `#[Index]` for the composite unique constraint and `#[Column]` with `references` for foreign keys:

```php title="packages/admin-auth/src/Entity/RolePermission.php"
<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Index;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('role_permissions')]
#[Index(['role_id', 'permission_id'], unique: true)]
#[Index(['permission_id'])]
class RolePermission extends Entity implements RolePermissionInterface
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column(references: 'roles.id', onDelete: 'CASCADE')]
    public int $roleId;

    #[Column(references: 'permissions.id', onDelete: 'CASCADE')]
    public int $permissionId;

    // ...
}
```

Generate and run the migrations from these entity definitions:

```bash
marko db:migrate
```

Marko reads the `#[Table]`, `#[Column]`, `#[Index]`, and `#[ForeignKey]` attributes from your entity classes, diffs them against the current database state, and auto-generates the necessary migration SQL. The unique index above has no `name:`, so Marko derives `role_permissions_role_id_permission_id_unique`. Single-column foreign keys use `references:` on the column, as here; reach for `#[ForeignKey]` when a key spans several columns or needs its own name (see [Composite and Named Foreign Keys](/docs/packages/database/#composite-and-named-foreign-keys)).

Next, create a super admin role and an initial admin user. Passwords are stored as bcrypt hashes by default, so hash one first:

```bash
php -r 'echo password_hash("your-password", PASSWORD_BCRYPT, ["cost" => 12]), PHP_EOL;'
```

Then insert both rows with your database client, pasting the hash in place of the placeholder:

```sql
INSERT INTO roles (name, slug, description, is_super_admin)
VALUES ('Super Admin', 'super-admin', 'Full access to all admin features', '1');

INSERT INTO admin_users (email, password, name, is_active)
VALUES ('admin@example.com', '$2y$12$YOUR_HASHED_PASSWORD', 'Admin', '1');

INSERT INTO admin_user_roles (user_id, role_id) VALUES (1, 1);
```

## Step 5: Register Permissions

You declare permissions with `#[AdminPermission]` attributes on an admin section class, which you'll create in the next step (`posts.view`, `posts.create`, `posts.edit` and `posts.delete`). You don't register them yourself: at boot, `marko/admin-auth` registers every `#[AdminPermission]` in `PermissionRegistryInterface`, grouped by the first segment of the key (`posts`). Registering the same key again by hand fails boot with an `AdminAuthException`.

Boot keeps permissions in memory and never writes to the database. To assign them to roles, write them to the `permissions` table once the section exists, and again after each deploy that changes permissions:

```bash
marko admin-auth:permissions:sync
```

The command inserts the permissions that are missing from the table and updates changed labels and groups. It lists permissions that are no longer registered, but deletes them only when you add `--prune` (see [Syncing Permissions to the Database](/docs/packages/admin-auth/#syncing-permissions-to-the-database)).

## Step 6: Create an Admin Section

Your admin code lives in its own module, `app/admin`. Marko only discovers a module whose `composer.json` sets `extra.marko.module` to `true`:

```json title="app/admin/composer.json"
{
    "name": "app/admin",
    "type": "marko-module",
    "autoload": {
        "psr-4": {
            "App\\Admin\\": "src/"
        }
    },
    "extra": {
        "marko": {
            "module": true
        }
    }
}
```

Admin sections organize your panel's sidebar navigation. Each section is a class that implements `AdminSectionInterface` and is decorated with the `#[AdminSection]` attribute:

```php title="app/admin/src/Section/PostsSection.php"
<?php

declare(strict_types=1);

namespace App\Admin\Section;

use Marko\Admin\Attributes\AdminPermission;
use Marko\Admin\Attributes\AdminSection;
use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\Contracts\MenuItemInterface;
use Marko\Admin\MenuItem;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\UrlGeneratorInterface;

#[AdminSection(id: 'posts', label: 'Posts', icon: 'file-text', sortOrder: 10)]
#[AdminPermission(id: 'posts.view', label: 'View Posts')]
#[AdminPermission(id: 'posts.create', label: 'Create Posts')]
#[AdminPermission(id: 'posts.edit', label: 'Edit Posts')]
#[AdminPermission(id: 'posts.delete', label: 'Delete Posts')]
readonly class PostsSection implements AdminSectionInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {}

    public function getId(): string
    {
        return 'posts';
    }

    public function getLabel(): string
    {
        return 'Posts';
    }

    public function getIcon(): string
    {
        return 'file-text';
    }

    public function getSortOrder(): int
    {
        return 10;
    }

    /**
     * @return array<MenuItemInterface>
     * @throws UrlGenerationException
     */
    public function getMenuItems(): array
    {
        return [
            new MenuItem(
                id: 'posts-list',
                label: 'All Posts',
                url: $this->urlGenerator->route('admin.posts.index'),
                icon: 'list',
                sortOrder: 0,
                permission: 'posts.view',
            ),
            new MenuItem(
                id: 'posts-create',
                label: 'Add New',
                url: $this->urlGenerator->route('admin.posts.create'),
                icon: 'plus',
                sortOrder: 10,
                permission: 'posts.create',
            ),
        ];
    }
}
```

There is nothing to register. At boot, `marko/admin` finds every `#[AdminSection]` class in your modules' `src/` directories and registers it in the shared `AdminSectionRegistryInterface`. The section is built through the container the first time the admin needs it, not at boot, so its constructor can inject repositories, and here `UrlGeneratorInterface`, without slowing down or breaking other requests and CLI commands. `route()` turns a route name into its URL. You give the routes `admin.posts.index` and `admin.posts.create` their names in the next step. `getId()` must return the same id as the attribute (`posts`), or the first admin page that builds the section fails with an `AdminException`. In production, run `marko discovery:cache` after adding or changing a section so the cached section list stays current.

The `AdminMenuBuilder` from `marko/admin-panel` automatically filters menu items based on the current user's permissions --- users only see items they have access to.

## Step 7: Build an Admin Controller with CRUD

The panel manages posts, so it needs an entity and a repository. If your project already has a `posts` table, use that module's entity and repository instead.

```php title="app/admin/src/Entity/Post.php"
<?php

declare(strict_types=1);

namespace App\Admin\Entity;

use Marko\Database\Attributes\Column;
use Marko\Database\Attributes\Table;
use Marko\Database\Entity\Entity;

#[Table('posts')]
class Post extends Entity
{
    #[Column(primaryKey: true, autoIncrement: true)]
    public ?int $id = null;

    #[Column]
    public string $title = '';

    #[Column(type: 'TEXT')]
    public string $body = '';
}
```

```php title="app/admin/src/Repository/PostRepository.php"
<?php

declare(strict_types=1);

namespace App\Admin\Repository;

use App\Admin\Entity\Post;
use Marko\Database\Repository\Repository;

class PostRepository extends Repository
{
    protected const string ENTITY_CLASS = Post::class;
}
```

Create the table:

```bash
marko db:migrate
```

Create a controller with routes protected by `AdminAuthMiddleware`. Use the `#[RequiresPermission]` attribute for fine-grained permission checks, and `ViewInterface` to render Latte templates. HTML forms can only send `GET` and `POST`, so updating and deleting are `POST` routes:

```php title="app/admin/src/Controller/PostController.php"
<?php

declare(strict_types=1);

namespace App\Admin\Controller;

use App\Admin\Entity\Post as PostEntity;
use App\Admin\Repository\PostRepository;
use Marko\AdminAuth\Attributes\RequiresPermission;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\Database\Attributes\BindEntity;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Exceptions\UrlGenerationException;
use Marko\Routing\Http\Response;
use Marko\Routing\RedirectorInterface;
use Marko\Security\Contracts\CsrfTokenManagerInterface;
use Marko\View\ViewInterface;

#[RoutePrefix(config: 'admin.route_prefix', namePrefix: 'admin.')]
#[Middleware(AdminAuthMiddleware::class)]
readonly class PostController
{
    public function __construct(
        private PostRepository $postRepository,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private ViewInterface $view,
        private RedirectorInterface $redirector,
    ) {}

    #[Get(path: '/posts', name: 'posts.index')]
    #[RequiresPermission(permission: 'posts.view')]
    public function index(): Response
    {
        return $this->view->render('admin::post/index', [
            'posts' => $this->postRepository->findAll(),
            'csrfToken' => $this->csrfTokenManager->get(),
        ]);
    }

    #[Get(path: '/posts/create', name: 'posts.create')]
    #[RequiresPermission(permission: 'posts.create')]
    public function create(): Response
    {
        return $this->view->render('admin::post/create', [
            'csrfToken' => $this->csrfTokenManager->get(),
        ]);
    }

    /**
     * @throws UrlGenerationException
     */
    #[Post(path: '/posts', name: 'posts.store')]
    #[RequiresPermission(permission: 'posts.create')]
    public function store(
        #[FromBody] string $title,
        #[FromBody] string $body,
    ): Response {
        return $this->saveAndRedirect(new PostEntity(), $title, $body);
    }

    #[Get(path: '/posts/{post}', name: 'posts.edit')]
    #[RequiresPermission(permission: 'posts.edit')]
    public function edit(
        #[BindEntity(PostRepository::class)] PostEntity $post,
    ): Response {
        return $this->view->render('admin::post/edit', [
            'post' => $post,
            'csrfToken' => $this->csrfTokenManager->get(),
        ]);
    }

    /**
     * @throws UrlGenerationException
     */
    #[Post(path: '/posts/{post}', name: 'posts.update')]
    #[RequiresPermission(permission: 'posts.edit')]
    public function update(
        #[BindEntity(PostRepository::class)] PostEntity $post,
        #[FromBody] string $title,
        #[FromBody] string $body,
    ): Response {
        return $this->saveAndRedirect($post, $title, $body);
    }

    /**
     * @throws UrlGenerationException
     */
    #[Post(path: '/posts/{post}/delete', name: 'posts.destroy')]
    #[RequiresPermission(permission: 'posts.delete')]
    public function destroy(
        #[BindEntity(PostRepository::class)] PostEntity $post,
    ): Response {
        $this->postRepository->delete($post);

        return $this->redirector->toRoute('admin.posts.index');
    }

    /**
     * @throws UrlGenerationException
     */
    private function saveAndRedirect(
        PostEntity $post,
        string $title,
        string $body,
    ): Response {
        $post->title = $title;
        $post->body = $body;

        $this->postRepository->save($post);

        return $this->redirector->toRoute('admin.posts.index');
    }
}
```

The parameters of each action say what it needs:

- `#[BindEntity]` loads the post whose id is in the URL. When there is no such post, the answer is a `404`. See [Entities from Route Parameters](/docs/packages/database/#entities-from-route-parameters).
- `#[FromBody]` reads a form field with the parameter's name. When the field is missing, the answer is a `400`. See [Binding Request Input](/docs/packages/routing/#binding-request-input).

Each route has a `name`, and `namePrefix` puts `admin.` in front of it. After a form post, `toRoute('admin.posts.index')` sends the browser back to the list.

`marko/admin-panel` brings in `marko/security`, which rejects any `POST` without a valid CSRF token. The controller passes the token to each template that has a form, and the form sends it back in a hidden `_token` field.

The templates live in your module's `resources/views/` directory. The post index template:

```latte title="app/admin/resources/views/post/index.latte"
{layout 'admin-panel::layout/base'}

{block content}
    <h1>All Posts</h1>

    <table>
        <thead>
            <tr>
                <th>Title</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            {foreach $posts as $post}
                <tr>
                    <td>{$post->title}</td>
                    <td>
                        <a href={route('admin.posts.edit', [post: $post->id])}>Edit</a>
                        <form method="post" action={route('admin.posts.destroy', [post: $post->id])}>
                            <input type="hidden" name="_token" value="{$csrfToken}">
                            <button type="submit">Delete</button>
                        </form>
                    </td>
                </tr>
            {/foreach}
        </tbody>
    </table>

    <a href={route('admin.posts.create')}>Add New</a>
{/block}
```

The create and edit templates:

```latte title="app/admin/resources/views/post/create.latte"
{layout 'admin-panel::layout/base'}

{block content}
    <h1>Add New Post</h1>

    <form method="post" action={route('admin.posts.store')}>
        <input type="hidden" name="_token" value="{$csrfToken}">
        <label>Title <input type="text" name="title" required></label>
        <label>Body <textarea name="body"></textarea></label>
        <button type="submit">Save</button>
    </form>
{/block}
```

```latte title="app/admin/resources/views/post/edit.latte"
{layout 'admin-panel::layout/base'}

{block content}
    <h1>Edit Post</h1>

    <form method="post" action={route('admin.posts.update', [post: $post->id])}>
        <input type="hidden" name="_token" value="{$csrfToken}">
        <label>Title <input type="text" name="title" value="{$post->title}" required></label>
        <label>Body <textarea name="body">{$post->body}</textarea></label>
        <button type="submit">Save</button>
    </form>
{/block}
```

Templates use the `admin-panel::layout/base` layout provided by `marko/admin-panel-latte`, which includes the common admin chrome and a sidebar. The sidebar lists the menu items you pass to the template as `$menuItems` (see Step 9). The links and form actions use `route()` with the names from the controller, and Latte adds the quotes around the attribute. The `{block content}` section is where your page content goes.

The `#[Middleware(AdminAuthMiddleware::class)]` attribute on the class applies authentication to every route in this controller. The `AdminAuthMiddleware` does two things:

1. Checks that the user is logged in --- an unauthenticated browser request on the session guard is redirected to `{prefix}/login` (`/admin/login` by default), while a request that wants JSON, or any request on a stateless guard such as the token guard, gets a 401
2. Checks the `#[RequiresPermission]` attribute on each action --- users without the required permission get a 403 Forbidden response

Super admin users (those with a role where `isSuperAdmin` is true) automatically bypass all permission checks.

## Step 8: Use the Admin Login Flow

The `LoginController` from `marko/admin-panel` provides built-in login and logout routes, under the `route_prefix` from Step 2 (`/admin` by default):

| Route | Method | Action |
|---|---|---|
| `{prefix}/login` | GET | Show login form |
| `{prefix}/login` | POST | Authenticate with email/password |
| `{prefix}/logout` | POST | Log out the current admin user |

Authentication uses the [admin guard](/docs/packages/admin-auth/#the-admin-guard) (`admin-auth.guard`, separate from your frontend guard) --- the `LoginController` calls `$guard->attempt($credentials)` with email and password from the form, and `$guard->logout()` for sign-out. The `AdminUserProvider` handles credential verification, loads the user's roles, and aggregates permission keys from the role-permission pivot table.

Start the server and log in at `http://localhost:8000/admin/login` (with the default prefix) with the email and password from Step 4:

```bash
marko up
```

After logging in you land on the dashboard. Your posts are at `http://localhost:8000/admin/posts`.

## Step 9: Build the Admin Dashboard

The `DashboardController` from `marko/admin-panel` renders the admin dashboard at the route prefix (`/admin` by default), protected by `AdminAuthMiddleware`. It provides the sections the current user can access, and that user, to the view:

```php
use Marko\AdminAuth\AdminGuardResolver;
use Marko\AdminPanel\Menu\AdminMenuBuilderInterface;

// Inside the dashboard controller:
$currentUser = $adminGuard->guard()->user();                         // The authenticated AdminUser
$sections = $adminMenuBuilder->buildDashboardSections($currentUser); // Sorted by sortOrder
```

Use the `AdminMenuBuilder` to construct the sidebar navigation filtered by the current user's permissions:

```php
use Marko\AdminPanel\Menu\AdminMenuBuilderInterface;
use Marko\AdminAuth\Entity\AdminUserInterface;

// Build the sidebar menu for the current admin user. $request is the Request,
// whose path marks the active item
$menu = $adminMenuBuilder->build(
    user: $currentUser,
    currentPath: $request->path(),
);

// Each menu entry contains:
// 'section' => AdminSectionInterface  (the section object)
// 'items'   => array<MenuItemInterface> (filtered by user permissions, sorted)
// 'active'  => bool (whether this section contains the active item)
// 'activeItemId' => string|null (ID of the active menu item)

// The base layout's sidebar takes one flat list of menu items
return $this->view->render('admin::post/index', [
    'posts' => $posts,
    'csrfToken' => $csrfToken,
    'menuItems' => array_merge(...array_column($menu, 'items')),
]);
```

You can also get the list of sections the user can access for dashboard cards:

```php
$dashboardSections = $adminMenuBuilder->buildDashboardSections(
    user: $currentUser,
);
```

## Step 10: Add an Admin API

The `marko/admin-api` package provides JSON API endpoints for headless admin access. It needs no configuration: its routes live under `/api/v1` inside the `route_prefix` (`/admin/api/v1` by default) and authenticate on the same admin guard as the panel (`admin-auth.guard`).

The package includes two built-in controllers:

**`MeController`** --- returns the authenticated admin user's profile at `GET {prefix}/api/v1/me`:

```json
{
    "data": {
        "id": 1,
        "email": "admin@example.com",
        "name": "Admin",
        "roles": [
            { "id": 1, "name": "Super Admin", "slug": "super-admin" }
        ],
        "permissions": []
    },
    "meta": []
}
```

`permissions` lists only the permissions assigned to the user's roles. It is empty here because a super admin passes every check without any.

**`SectionController`** --- lists admin sections at `GET {prefix}/api/v1/sections` and shows a single section with its menu items at `GET {prefix}/api/v1/sections/{id}`.

Both controllers use `AdminAuthMiddleware`, so requests require a valid admin session. A state-changing request such as `POST` or `DELETE` also needs the CSRF token: send the value of the `XSRF-TOKEN` cookie in an `X-XSRF-TOKEN` header. Use the `ApiResponse` helper for consistent JSON responses in your own admin API controllers:

```php title="app/admin/src/Controller/PostApiController.php"
<?php

declare(strict_types=1);

namespace App\Admin\Controller;

use App\Admin\Entity\Post as PostEntity;
use App\Admin\Repository\PostRepository;
use JsonException;
use Marko\AdminApi\ApiResponse;
use Marko\AdminAuth\Attributes\RequiresPermission;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\Database\Attributes\BindEntity;
use Marko\Routing\Attributes\Delete;
use Marko\Routing\Attributes\FromBody;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\Post;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Http\Response;

#[RoutePrefix('/api/v1', config: 'admin.route_prefix')]
#[Middleware(AdminAuthMiddleware::class)]
readonly class PostApiController
{
    public function __construct(
        private PostRepository $postRepository,
    ) {}

    /**
     * @throws JsonException
     */
    #[Get(path: '/posts')]
    #[RequiresPermission(permission: 'posts.view')]
    public function index(): Response
    {
        return ApiResponse::success(data: $this->postRepository->findAll()->toArray());
    }

    /**
     * @throws JsonException
     */
    #[Post(path: '/posts')]
    #[RequiresPermission(permission: 'posts.create')]
    public function store(
        #[FromBody] string $title,
        #[FromBody] string $body,
    ): Response {
        $post = new PostEntity();
        $post->title = $title;
        $post->body = $body;

        $this->postRepository->save($post);

        return ApiResponse::created(data: [
            'id' => $post->id,
            'title' => $post->title,
        ]);
    }

    /**
     * @throws JsonException
     */
    #[Delete(path: '/posts/{post}')]
    #[RequiresPermission(permission: 'posts.delete')]
    public function destroy(
        #[BindEntity(PostRepository::class)] PostEntity $post,
    ): Response {
        $this->postRepository->delete($post);

        return ApiResponse::success();
    }
}
```

`#[FromBody]` reads the JSON body here, because the request's `Content-Type` is `application/json`. The same attribute reads the form fields in Step 7.

The `ApiResponse` class provides these factory methods:

| Method | Status Code | Use Case |
|---|---|---|
| `ApiResponse::success()` | 200 | Successful read/update |
| `ApiResponse::created()` | 201 | Resource created |
| `ApiResponse::paginated()` | 200 | Paginated list responses |

For errors, throw an `HttpException` instead (for example `throw HttpException::conflict('That title is already taken.');`). The routing pipeline renders it as `{"message": ...}`, the same shape as the `401` and `403` responses of the admin auth middleware and the `404` of `#[BindEntity]`. See [Errors and HTTP Exceptions](/docs/packages/routing/#errors-and-http-exceptions).

## Step 11: Manage Roles and Permissions

Use the repository interfaces to manage roles and their permissions:

```php
use Marko\AdminAuth\Entity\Role;
use Marko\AdminAuth\Repository\RoleRepositoryInterface;
use Marko\AdminAuth\Repository\PermissionRepositoryInterface;
use Marko\AdminAuth\Repository\AdminUserRepositoryInterface;

// Create a new role
$role = new Role();
$role->name = 'Editor';
$role->slug = 'editor';
$role->description = 'Can manage posts but not users';
$role->isSuperAdmin = '0';
$roleRepository->save($role);

// Assign permissions to the role
$viewPermission = $permissionRepository->findByKey('posts.view');
$editPermission = $permissionRepository->findByKey('posts.edit');

$roleRepository->syncPermissions(
    roleId: $role->id,
    permissionIds: [$viewPermission->id, $editPermission->id],
);

// Assign the role to an admin user
$adminUserRepository->syncRoles(
    userId: $adminUser->id,
    roleIds: [$role->id],
);
```

Check a user's roles and permissions:

```php
use Marko\AdminAuth\Entity\AdminUserInterface;

// Check a specific permission
$canEdit = $adminUser->hasPermission('posts.edit');

// Check a specific role
$isEditor = $adminUser->hasRole('editor');

// Get all permission keys
$permissions = $adminUser->getPermissionKeys();

// Get all roles
$roles = $adminUser->getRoles();
```

The `PermissionRegistry` also supports wildcard matching --- a user with the permission key `posts.*` matches any permission starting with `posts.`:

```php
use Marko\AdminAuth\Contracts\PermissionRegistryInterface;

// Check if a pattern matches a specific key
$permissionRegistry->matches('posts.*', 'posts.edit');   // true
$permissionRegistry->matches('posts.*', 'users.view');   // false
$permissionRegistry->matches('*', 'anything');            // true
```

## Step 12: Create Dashboard Widgets

Add a class that implements `DashboardWidgetInterface` and carries `#[DashboardWidget]`, and it appears on your admin dashboard by itself. The attribute gives the widget its id, its label and the permission a user needs to see it. Use `posts.view`, which you registered in Step 6:

```php title="app/admin/src/Widget/RecentPostsWidget.php"
<?php

declare(strict_types=1);

namespace App\Admin\Widget;

use Marko\Admin\Attributes\DashboardWidget;
use Marko\Admin\Contracts\DashboardWidgetInterface;
use Marko\View\ViewInterface;

#[DashboardWidget(
    id: 'recent-posts',
    label: 'Recent Posts',
    permission: 'posts.view',
    sortOrder: 10,
)]
readonly class RecentPostsWidget implements DashboardWidgetInterface
{
    public function __construct(
        private ViewInterface $view,
    ) {}

    public function render(): string
    {
        $posts = []; // Fetch recent posts from your repository

        return $this->view->renderToString('admin::widget/recent-posts', [
            'posts' => $posts,
        ]);
    }
}
```

With a corresponding Latte template:

```latte title="app/admin/resources/views/widget/recent-posts.latte"
<div class="widget">
    <ul n:if="$posts">
        {foreach $posts as $post}
            <li>
                <a href={route('admin.posts.edit', [post: $post->id])}>{$post->title}</a>
            </li>
        {/foreach}
    </ul>
    <p n:if="!$posts">No recent posts.</p>
</div>
```

The dashboard prints the label from the attribute above the widget, so the template doesn't repeat it. Only users with `posts.view` see the widget. If you use the discovery cache, run `marko discovery:cache` again after adding the widget. See [Creating Dashboard Widgets](/docs/packages/admin/#creating-dashboard-widgets) for the full rules.

## What You've Learned

- Installing and configuring the admin package stack (`marko/admin`, `marko/admin-panel`, `marko/admin-auth`, `marko/admin-api`)
- Setting up admin authentication on the separate [admin guard](/docs/packages/admin-auth/#the-admin-guard)
- Creating roles, permissions, and assigning them to admin users
- Building admin sections with [`#[AdminSection]`](/docs/packages/admin/) and [`MenuItem`](/docs/packages/admin/) for sidebar navigation
- Protecting controllers with [`AdminAuthMiddleware`](/docs/packages/admin-auth/) and [`#[RequiresPermission]`](/docs/packages/admin-auth/)
- Binding [entities](/docs/packages/database/#entities-from-route-parameters) and [form fields](/docs/packages/routing/#binding-request-input) to controller parameters
- Building links and redirects from [route names](/docs/packages/routing/#named-routes-and-url-generation), so they follow the route prefix
- Using the [`AdminMenuBuilder`](/docs/packages/admin-panel/) to render permission-filtered navigation
- Building admin API endpoints with [`ApiResponse`](/docs/packages/admin-api/)
- Managing roles and permissions with the [repository interfaces](/docs/packages/admin-auth/)
- Creating dashboard widgets with [`#[DashboardWidget]`](/docs/packages/admin/#creating-dashboard-widgets)

## Next Steps

- [Build a REST API](/docs/tutorials/build-a-rest-api/) --- create a public-facing JSON API alongside your admin panel
- [Build a Blog](/docs/tutorials/build-a-blog/) --- add a frontend to complement your admin CRUD
- [Create a Custom Module](/docs/tutorials/custom-module/) --- package your admin section as a reusable Composer module
