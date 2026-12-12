<?php

declare(strict_types=1);

namespace Marko\AdminApi\Tests\Unit\Controller;

use Marko\Admin\AdminSectionRegistry;
use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\Discovery\AdminSectionDefinition;
use Marko\Admin\Exceptions\AdminException;
use Marko\Admin\MenuItem;
use Marko\AdminApi\Controller\SectionController;
use Marko\AdminApi\Tests\Fixtures\FixedAdminGuardResolver;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Entity\Role;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\AdminAuth\PermissionRegistry;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Core\Container\Container;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\Response;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeGuard;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

class UnbuildableSection implements AdminSectionInterface
{
    public function __construct()
    {
        throw new RuntimeException('database is down');
    }

    public function getId(): string
    {
        return 'broken';
    }

    public function getLabel(): string
    {
        return 'Broken';
    }

    public function getIcon(): string
    {
        return '';
    }

    public function getSortOrder(): int
    {
        return 0;
    }

    public function getMenuItems(): array
    {
        return [];
    }
}

/**
 * Checks permissions by exact key only, so a wildcard grant is left to the controller.
 */
class ExactKeyAdminUser extends AdminUser
{
    public function hasPermission(
        string $key,
    ): bool {
        return in_array($key, $this->getPermissionKeys(), true);
    }
}

function createRegistryWithUnbuildableSection(): AdminSectionRegistry
{
    $registry = new AdminSectionRegistry(new Container());
    $registry->registerDefinition(new AdminSectionDefinition(
        className: UnbuildableSection::class,
        id: 'broken',
        label: 'Broken',
        icon: '',
        sortOrder: 0,
    ));

    return $registry;
}

function createTestSection(
    string $id,
    string $label,
    string $icon,
    int $sortOrder,
    array $menuItems = [],
): AdminSectionInterface {
    return new readonly class ($id, $label, $icon, $sortOrder, $menuItems) implements AdminSectionInterface
    {
        public function __construct(
            private string $id,
            private string $label,
            private string $icon,
            private int $sortOrder,
            private array $menuItems,
        ) {}

        public function getId(): string
        {
            return $this->id;
        }

        public function getLabel(): string
        {
            return $this->label;
        }

        public function getIcon(): string
        {
            return $this->icon;
        }

        public function getSortOrder(): int
        {
            return $this->sortOrder;
        }

        public function getMenuItems(): array
        {
            return $this->menuItems;
        }
    };
}

function catchSectionHttpException(
    callable $action,
): HttpException {
    try {
        $action();
    } catch (HttpException $exception) {
        return $exception;
    }

    throw new RuntimeException('Expected the controller to throw an HttpException.');
}

function createTestAdminUser(
    array $roles = [],
    array $permissionKeys = [],
): AdminUser {
    $user = new AdminUser();
    $user->id = 1;
    $user->email = 'admin@example.com';
    $user->password = 'hashed';
    $user->name = 'Admin User';
    $user->setRoles(roles: $roles, permissionKeys: $permissionKeys);

    return $user;
}

function createEditorUser(
    array $permissionKeys,
): AdminUser {
    $editorRole = new Role();
    $editorRole->id = 2;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';

    return createTestAdminUser(roles: [$editorRole], permissionKeys: $permissionKeys);
}

function createSectionDetailController(
    AdminSectionRegistry $registry,
    AuthenticatableInterface $user,
): SectionController {
    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $guard->setUser($user);

    return new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );
}

it('returns list of admin sections on GET /admin/api/v1/sections', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10));
    $registry->register(createTestSection('sales', 'Sales', 'cart', 20));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $superAdminRole = new Role();
    $superAdminRole->id = 1;
    $superAdminRole->name = 'Super Admin';
    $superAdminRole->slug = 'super-admin';
    $superAdminRole->isSuperAdmin = '1';
    $guard->setUser(createTestAdminUser(roles: [$superAdminRole]));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    $response = $controller->index();
    $body = json_decode($response->body(), true);

    expect($response)->toBeInstanceOf(Response::class)
        ->and($response->statusCode())->toBe(200)
        ->and($response->headers()['Content-Type'])->toBe('application/json')
        ->and($body)->toHaveKey('data')
        ->and($body)->toHaveKey('meta')
        ->and($body['data'])->toHaveCount(2)
        ->and($body['data'][0]['id'])->toBe('catalog')
        ->and($body['data'][0]['label'])->toBe('Catalog')
        ->and($body['data'][0]['icon'])->toBe('box')
        ->and($body['data'][0]['sort_order'])->toBe(10)
        ->and($body['data'][1]['id'])->toBe('sales')
        ->and($body['data'][1]['label'])->toBe('Sales')
        ->and($body['data'][1]['icon'])->toBe('cart')
        ->and($body['data'][1]['sort_order'])->toBe(20);
});

it('filters sections by user permissions', function (): void {
    $registry = new AdminSectionRegistry(new Container());

    // Catalog section with menu items requiring catalog.* permissions
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
        new MenuItem(
            id: 'categories',
            label: 'Categories',
            url: '/admin/catalog/categories',
            permission: 'catalog.categories.view',
        ),
    ]));

    // Sales section with menu items requiring sales.* permissions
    $registry->register(createTestSection('sales', 'Sales', 'cart', 20, [
        new MenuItem(id: 'orders', label: 'Orders', url: '/admin/sales/orders', permission: 'sales.orders.view'),
    ]));

    // System section with menu items requiring system.* permissions
    $registry->register(createTestSection('system', 'System', 'cog', 30, [
        new MenuItem(
            id: 'config',
            label: 'Configuration',
            url: '/admin/system/config',
            permission: 'system.config.view',
        ),
    ]));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 2;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';

    // User only has catalog permissions, not sales or system
    $guard->setUser(createTestAdminUser(
        roles: [$editorRole],
        permissionKeys: ['catalog.products.view', 'catalog.categories.view'],
    ));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    $response = $controller->index();
    $body = json_decode($response->body(), true);

    // Should only see catalog section since user only has catalog permissions
    expect($body['data'])->toHaveCount(1)
        ->and($body['data'][0]['id'])->toBe('catalog');
});

it('returns section detail with menu items on GET /admin/api/v1/sections/{id}', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            icon: 'package',
            sortOrder: 10,
            permission: 'catalog.products.view',
        ),
        new MenuItem(
            id: 'categories',
            label: 'Categories',
            url: '/admin/catalog/categories',
            icon: 'folder',
            sortOrder: 20,
            permission: 'catalog.categories.view',
        ),
    ]));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $superAdminRole = new Role();
    $superAdminRole->id = 1;
    $superAdminRole->name = 'Super Admin';
    $superAdminRole->slug = 'super-admin';
    $superAdminRole->isSuperAdmin = '1';
    $guard->setUser(createTestAdminUser(roles: [$superAdminRole]));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    $response = $controller->show('catalog');
    $body = json_decode($response->body(), true);

    expect($response)->toBeInstanceOf(Response::class)
        ->and($response->statusCode())->toBe(200)
        ->and($response->headers()['Content-Type'])->toBe('application/json')
        ->and($body)->toHaveKey('data')
        ->and($body['data']['id'])->toBe('catalog')
        ->and($body['data']['label'])->toBe('Catalog')
        ->and($body['data']['icon'])->toBe('box')
        ->and($body['data']['sort_order'])->toBe(10)
        ->and($body['data']['menu_items'])->toHaveCount(2)
        ->and($body['data']['menu_items'][0]['id'])->toBe('products')
        ->and($body['data']['menu_items'][0]['label'])->toBe('Products')
        ->and($body['data']['menu_items'][0]['url'])->toBe('/admin/catalog/products')
        ->and($body['data']['menu_items'][0]['icon'])->toBe('package')
        ->and($body['data']['menu_items'][0]['sort_order'])->toBe(10)
        ->and($body['data']['menu_items'][0]['permission'])->toBe('catalog.products.view')
        ->and($body['data']['menu_items'][1]['id'])->toBe('categories')
        ->and($body['data']['menu_items'][1]['label'])->toBe('Categories');
});

it('throws a 404 HttpException for an unknown section', function (): void {
    $registry = new AdminSectionRegistry(new Container());

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $superAdminRole = new Role();
    $superAdminRole->id = 1;
    $superAdminRole->name = 'Super Admin';
    $superAdminRole->slug = 'super-admin';
    $superAdminRole->isSuperAdmin = '1';
    $guard->setUser(createTestAdminUser(roles: [$superAdminRole]));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    $exception = catchSectionHttpException(fn () => $controller->show('nonexistent'));

    expect($exception->getStatusCode())->toBe(404)
        ->and($exception->getResponseData())->toBe(['message' => "Section 'nonexistent' not found"]);
});

it('uses the ApiResponse envelope for every successful response', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $superAdminRole = new Role();
    $superAdminRole->id = 1;
    $superAdminRole->name = 'Super Admin';
    $superAdminRole->slug = 'super-admin';
    $superAdminRole->isSuperAdmin = '1';
    $guard->setUser(createTestAdminUser(roles: [$superAdminRole]));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    // Index response has data and meta keys
    $indexBody = json_decode($controller->index()->body(), true);

    // Show response has data and meta keys
    $showBody = json_decode($controller->show('catalog')->body(), true);

    expect($indexBody)->toHaveKey('data')
        ->and($indexBody)->toHaveKey('meta')
        ->and($showBody)->toHaveKey('data')
        ->and($showBody)->toHaveKey('meta');
});

it('shows catalog sections to a user granted the catalog wildcard permission', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
    ]));
    $registry->register(createTestSection('sales', 'Sales', 'cart', 20, [
        new MenuItem(id: 'orders', label: 'Orders', url: '/admin/sales/orders', permission: 'sales.orders.view'),
    ]));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 2;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';
    $guard->setUser(createTestAdminUser(
        roles: [$editorRole],
        permissionKeys: ['catalog.*'],
    ));

    $permissionRegistry = new PermissionRegistry();
    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: $permissionRegistry,
    );

    $response = $controller->index();
    $body = json_decode($response->body(), true);

    expect($body['data'])->toHaveCount(1)
        ->and($body['data'][0]['id'])->toBe('catalog');
});

it('hides sections the user has no matching permission for', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
    ]));
    $registry->register(createTestSection('sales', 'Sales', 'cart', 20, [
        new MenuItem(id: 'orders', label: 'Orders', url: '/admin/sales/orders', permission: 'sales.orders.view'),
    ]));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 2;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';
    $guard->setUser(createTestAdminUser(
        roles: [$editorRole],
        permissionKeys: ['system.config.view'],
    ));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    $response = $controller->index();
    $body = json_decode($response->body(), true);

    expect($body['data'])->toBeEmpty();
});

it('shows a section to a user with the exact permission', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
    ]));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 2;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';
    $guard->setUser(createTestAdminUser(
        roles: [$editorRole],
        permissionKeys: ['catalog.products.view'],
    ));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    $response = $controller->index();
    $body = json_decode($response->body(), true);

    expect($body['data'])->toHaveCount(1)
        ->and($body['data'][0]['id'])->toBe('catalog');
});

it('throws a 404 HttpException when the user cannot access any menu item in the section', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
    ]));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 2;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';
    $guard->setUser(createTestAdminUser(
        roles: [$editorRole],
        permissionKeys: ['sales.orders.view'],
    ));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    $exception = catchSectionHttpException(fn () => $controller->show('catalog'));

    expect($exception->getStatusCode())->toBe(404)
        ->and($exception->getResponseData())->toBe(['message' => "Section 'catalog' not found"]);
});

it('returns the section from show for an accessible section', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
    ]));

    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $editorRole = new Role();
    $editorRole->id = 2;
    $editorRole->name = 'Editor';
    $editorRole->slug = 'editor';
    $guard->setUser(createTestAdminUser(
        roles: [$editorRole],
        permissionKeys: ['catalog.*'],
    ));

    $controller = new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );

    $response = $controller->show('catalog');
    $body = json_decode($response->body(), true);

    expect($response->statusCode())->toBe(200)
        ->and($body['data']['id'])->toBe('catalog');
});

function createSectionControllerFor(
    FakeGuard $guard,
): SectionController {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
    ]));
    $registry->register(createTestSection('dashboard', 'Dashboard', 'home', 0));

    return new SectionController(
        sectionRegistry: $registry,
        adminGuard: new FixedAdminGuardResolver($guard),
        permissionRegistry: new PermissionRegistry(),
    );
}

it('lists no sections for an authenticated user that is not an admin user', function (): void {
    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $guard->setUser(new FakeAuthenticatable(id: 7));

    $body = json_decode(createSectionControllerFor($guard)->index()->body(), true);

    expect($body['data'])->toBe([]);
});

it('lists no sections when no user is authenticated', function (): void {
    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);

    $body = json_decode(createSectionControllerFor($guard)->index()->body(), true);

    expect($body['data'])->toBe([]);
});

it('throws a 404 HttpException from show for an authenticated user that is not an admin user', function (): void {
    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $guard->setUser(new FakeAuthenticatable(id: 7));
    $controller = createSectionControllerFor($guard);

    $exception = catchSectionHttpException(fn () => $controller->show('catalog'));

    expect($exception->getStatusCode())->toBe(404)
        ->and($exception->getResponseData())->toBe(['message' => "Section 'catalog' not found"]);
});

it('throws a 404 HttpException from show when no user is authenticated', function (): void {
    $guard = new FakeGuard(name: 'admin-api', attemptResult: false);
    $controller = createSectionControllerFor($guard);

    $exception = catchSectionHttpException(fn () => $controller->show('dashboard'));

    expect($exception->getStatusCode())->toBe(404);
});

it('applies AdminAuthMiddleware to all routes', function (): void {
    $reflection = new ReflectionClass(SectionController::class);

    // Check class-level Middleware attribute
    $middlewareAttributes = $reflection->getAttributes(Middleware::class);

    // Verify route attributes exist on methods
    $indexRouteAttributes = (new ReflectionMethod(SectionController::class, 'index'))->getAttributes(Get::class);
    $showRouteAttributes = (new ReflectionMethod(SectionController::class, 'show'))->getAttributes(Get::class);

    expect($middlewareAttributes)->toHaveCount(1)
        ->and($middlewareAttributes[0]->newInstance()->middleware)->toContain(AdminAuthMiddleware::class)
        ->and($indexRouteAttributes)->toHaveCount(1)
        ->and($showRouteAttributes)->toHaveCount(1);
});

it('leaves out menu items the user has no permission for', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
        new MenuItem(
            id: 'categories',
            label: 'Categories',
            url: '/admin/catalog/categories',
            permission: 'catalog.categories.view',
        ),
    ]));
    $controller = createSectionDetailController($registry, createEditorUser(['catalog.products.view']));

    $body = json_decode($controller->show('catalog')->body(), true);

    expect(array_column($body['data']['menu_items'], 'id'))->toBe(['products']);
});

it('keeps items without a permission, and items covered by a wildcard permission', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(id: 'overview', label: 'Overview', url: '/admin/catalog'),
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
        new MenuItem(id: 'orders', label: 'Orders', url: '/admin/sales/orders', permission: 'sales.orders.view'),
    ]));
    $user = new ExactKeyAdminUser();
    $user->id = 1;
    $user->email = 'admin@example.com';
    $user->password = 'hashed';
    $user->name = 'Admin User';
    $user->setRoles(roles: [], permissionKeys: ['catalog.*']);
    $controller = createSectionDetailController($registry, $user);

    $body = json_decode($controller->show('catalog')->body(), true);

    expect(array_column($body['data']['menu_items'], 'id'))->toBe(['overview', 'products']);
});

it('returns menu_items as a JSON array when the first item is filtered out', function (): void {
    $registry = new AdminSectionRegistry(new Container());
    $registry->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'categories',
            label: 'Categories',
            url: '/admin/catalog/categories',
            permission: 'catalog.categories.view',
        ),
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
    ]));
    $controller = createSectionDetailController($registry, createEditorUser(['catalog.products.view']));

    $response = $controller->show('catalog');
    $menuItems = json_decode($response->body(), true)['data']['menu_items'];

    expect(array_is_list($menuItems))->toBeTrue()
        ->and(array_column($menuItems, 'id'))->toBe(['products'])
        ->and($response->body())->toContain('"menu_items":[');
});

it('answers 404 for an unknown section and for a section the user cannot see, with the same body', function (): void {
    $user = createEditorUser(['sales.orders.view']);
    $withoutSection = new AdminSectionRegistry(new Container());
    $withHiddenSection = new AdminSectionRegistry(new Container());
    $withHiddenSection->register(createTestSection('catalog', 'Catalog', 'box', 10, [
        new MenuItem(
            id: 'products',
            label: 'Products',
            url: '/admin/catalog/products',
            permission: 'catalog.products.view',
        ),
    ]));

    $unknown = catchSectionHttpException(
        fn () => createSectionDetailController($withoutSection, $user)->show('catalog'),
    );
    $hidden = catchSectionHttpException(
        fn () => createSectionDetailController($withHiddenSection, $user)->show('catalog'),
    );

    expect($hidden->getStatusCode())->toBe(404)
        ->and($hidden->getStatusCode())->toBe($unknown->getStatusCode())
        ->and($hidden->getHeaders())->toBe($unknown->getHeaders())
        ->and($hidden->getResponseData())->toBe($unknown->getResponseData());
});

it('lets a section build failure through instead of answering 404', function (): void {
    $controller = createSectionDetailController(
        createRegistryWithUnbuildableSection(),
        createEditorUser(['catalog.products.view']),
    );

    expect(fn () => $controller->show('broken'))->toThrow(AdminException::class, 'database is down');
});

it('answers 404 to a user who is not an admin, even for a section that cannot be built', function (): void {
    $registry = createRegistryWithUnbuildableSection();
    $guardWithoutUser = new FakeGuard(name: 'admin-api', attemptResult: false);
    $guardWithPlainUser = new FakeGuard(name: 'admin-api', attemptResult: false);
    $guardWithPlainUser->setUser(new FakeAuthenticatable(id: 7));

    foreach ([$guardWithPlainUser, $guardWithoutUser] as $guard) {
        $controller = new SectionController(
            sectionRegistry: $registry,
            adminGuard: new FixedAdminGuardResolver($guard),
            permissionRegistry: new PermissionRegistry(),
        );

        $exception = catchSectionHttpException(fn () => $controller->show('broken'));

        expect($exception->getStatusCode())->toBe(404)
            ->and($exception->getResponseData())->toBe(['message' => "Section 'broken' not found"]);
    }
});
