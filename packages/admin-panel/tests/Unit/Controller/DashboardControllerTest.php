<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Tests\Unit\Controller;

use LogicException;
use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\Contracts\AdminSectionRegistryInterface;
use Marko\Admin\Contracts\DashboardWidgetInterface;
use Marko\Admin\Contracts\MenuItemInterface;
use Marko\Admin\DashboardWidgetRegistry;
use Marko\Admin\Discovery\AdminSectionDefinition;
use Marko\Admin\Discovery\DashboardWidgetDefinition;
use Marko\Admin\MenuItem;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Entity\Role;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\AdminPanel\Config\AdminPanelConfig;
use Marko\AdminPanel\Controller\DashboardController;
use Marko\AdminPanel\Dashboard\DashboardWidgetRenderer;
use Marko\AdminPanel\Menu\AdminMenuBuilder;
use Marko\AdminPanel\Tests\Fixtures\FixedAdminGuardResolver;
use Marko\Core\Container\Container;
use Marko\Core\Environment\AppEnvironment;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Testing\Fake\FakeAuthenticatable;
use Marko\Testing\Fake\FakeConfigRepository;
use Marko\Testing\Fake\FakeGuard;
use Marko\Testing\Fake\FakeSession;
use Marko\View\ViewInterface;
use ReflectionMethod;

// Stub for ViewInterface
class StubView implements ViewInterface
{
    public string $lastTemplate = '';

    /** @var array<string, mixed> */
    public array $lastData = [];

    public function render(
        string $template,
        array $data = [],
    ): Response {
        $this->lastTemplate = $template;
        $this->lastData = $data;

        return Response::html('<html>rendered</html>');
    }

    public function renderToString(
        string $template,
        array $data = [],
    ): string {
        $this->lastTemplate = $template;
        $this->lastData = $data;

        return '<html>rendered</html>';
    }
}

// Stub for AdminSectionRegistryInterface
class StubSectionRegistry implements AdminSectionRegistryInterface
{
    /** @var array<AdminSectionInterface> */
    private array $sections = [];

    public function register(
        AdminSectionInterface $section,
    ): void {
        $this->sections[$section->getId()] = $section;
    }

    public function registerDefinition(
        AdminSectionDefinition $definition,
    ): void {
        throw new LogicException('Register built sections with register() in this test');
    }

    public function all(): array
    {
        return array_values($this->sections);
    }

    public function get(
        string $id,
    ): AdminSectionInterface {
        return $this->sections[$id];
    }
}

// Stub for AdminSectionInterface
readonly class StubAdminSection implements AdminSectionInterface
{
    /**
     * @param array<MenuItemInterface> $menuItems
     */
    public function __construct(
        private string $id,
        private string $label,
        private string $icon = 'default',
        private int $sortOrder = 0,
        private array $menuItems = [],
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
}

function createDashboardSection(
    string $id,
    string $label,
    int $sortOrder = 0,
): StubAdminSection {
    return new StubAdminSection(
        id: $id,
        label: $label,
        sortOrder: $sortOrder,
        menuItems: [
            new MenuItem(
                id: "$id-index",
                label: $label,
                url: "/admin/$id",
                permission: "$id.view",
            ),
        ],
    );
}

function createDashboardAdminUser(
    bool $superAdmin = false,
    array $permissionKeys = [],
): AdminUser {
    $role = new Role();
    $role->id = 1;
    $role->name = $superAdmin ? 'Super Admin' : 'Editor';
    $role->slug = $superAdmin ? 'super-admin' : 'editor';
    $role->isSuperAdmin = $superAdmin ? '1' : '0';

    $user = new AdminUser();
    $user->id = 5;
    $user->email = 'admin@example.com';
    $user->password = 'hashed';
    $user->name = 'Admin User';
    $user->setRoles(roles: [$role], permissionKeys: $permissionKeys);

    return $user;
}

// Stub for DashboardWidgetInterface
class StubDashboardWidget implements DashboardWidgetInterface
{
    public function render(): string
    {
        return '<p>stub widget</p>';
    }
}

function createDashboardController(
    StubView $view,
    StubSectionRegistry $registry,
    FakeGuard $guard,
    string $pageTitle = 'Marko Admin',
    ?DashboardWidgetRegistry $widgetRegistry = null,
    ?FakeSession $session = null,
): DashboardController {
    $container = new Container();

    return new DashboardController(
        view: $view,
        menuBuilder: new AdminMenuBuilder($registry),
        adminGuard: new FixedAdminGuardResolver($guard),
        config: new AdminPanelConfig(new FakeConfigRepository([
            'admin-panel.page_title' => $pageTitle,
        ])),
        dashboardWidgetRenderer: new DashboardWidgetRenderer(
            $widgetRegistry ?? new DashboardWidgetRegistry($container),
            new AppEnvironment(),
            $container,
        ),
        session: $session ?? new FakeSession(),
    );
}

it('requires authentication via AdminAuthMiddleware for dashboard', function (): void {
    $middlewareAttributes = (new ReflectionMethod(DashboardController::class, 'index'))->getAttributes(
        Middleware::class,
    );

    expect($middlewareAttributes)->toHaveCount(1)
        ->and($middlewareAttributes[0]->newInstance()->middleware)->toContain(AdminAuthMiddleware::class);
});

it('renders dashboard template with registered sections on GET /admin', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $registry->register(createDashboardSection('catalog', 'Catalog'));
    $registry->register(createDashboardSection('content', 'Content'));
    $guard->setUser(createDashboardAdminUser(superAdmin: true));

    $response = createDashboardController($view, $registry, $guard)->index(new Request());

    expect($response->statusCode())->toBe(200)
        ->and($response->headers())->toHaveKey('Content-Type')
        ->and($response->headers()['Content-Type'])->toContain('text/html')
        ->and($view->lastTemplate)->toBe('admin-panel::dashboard/index')
        ->and($view->lastData)->toHaveKey('sections')
        ->and($view->lastData['sections'])->toHaveCount(2);
});

it('passes admin sections to dashboard template for display', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $registry->register(createDashboardSection('catalog', 'Catalog', 10));
    $registry->register(createDashboardSection('content', 'Content', 20));
    $registry->register(createDashboardSection('settings', 'Settings', 30));
    $guard->setUser(createDashboardAdminUser(superAdmin: true));

    createDashboardController($view, $registry, $guard)->index(new Request());

    $sections = $view->lastData['sections'];

    expect($sections)->toHaveCount(3)
        ->and($sections[0]->getId())->toBe('catalog')
        ->and($sections[0]->getLabel())->toBe('Catalog')
        ->and($sections[1]->getId())->toBe('content')
        ->and($sections[2]->getId())->toBe('settings');
});

it('shows a low-privilege admin only the sections they have permission for', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $registry->register(createDashboardSection('catalog', 'Catalog'));
    $registry->register(createDashboardSection('content', 'Content'));
    $registry->register(createDashboardSection('settings', 'Settings'));
    $guard->setUser(createDashboardAdminUser(permissionKeys: ['content.view']));

    createDashboardController($view, $registry, $guard)->index(new Request());

    $sections = $view->lastData['sections'];

    expect($sections)->toHaveCount(1)
        ->and($sections[0]->getId())->toBe('content');
});

it('shows no sections to an authenticated user that is not an admin user', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $registry->register(createDashboardSection('catalog', 'Catalog'));
    $guard->setUser(new FakeAuthenticatable(id: 9));

    createDashboardController($view, $registry, $guard)->index(new Request());

    expect($view->lastData['sections'])->toBeEmpty();
});

it('passes current user to base layout template', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $user = createDashboardAdminUser(superAdmin: true);
    $guard->setUser($user);

    createDashboardController($view, $registry, $guard)->index(new Request());

    expect($view->lastData)->toHaveKey('currentUser')
        ->and($view->lastData['currentUser'])->toBe($user)
        ->and($view->lastData['currentUser']->getAuthIdentifier())->toBe(5);
});

it('passes the configured admin-panel.page_title to the template as pageTitle', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $guard->setUser(createDashboardAdminUser(superAdmin: true));

    createDashboardController($view, $registry, $guard, pageTitle: 'Acme Back Office')->index(new Request());

    expect($view->lastData)->toHaveKey('pageTitle')
        ->and($view->lastData['pageTitle'])->toBe('Acme Back Office');
});

it('passes the menu items the user may see to the dashboard template', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $registry->register(createDashboardSection('catalog', 'Catalog', 10));
    $registry->register(createDashboardSection('content', 'Content', 20));
    $guard->setUser(createDashboardAdminUser(superAdmin: true));

    createDashboardController($view, $registry, $guard)->index(new Request());

    expect($view->lastData)->toHaveKey('menuItems')
        ->and($view->lastData['menuItems'])->toHaveCount(2)
        ->and($view->lastData['menuItems'][0])->toBeInstanceOf(MenuItemInterface::class)
        ->and($view->lastData['menuItems'][0]->getUrl())->toBe('/admin/catalog')
        ->and($view->lastData['menuItems'][1])->toBeInstanceOf(MenuItemInterface::class)
        ->and($view->lastData['menuItems'][1]->getUrl())->toBe('/admin/content');
});

it('leaves out menu items the user has no permission for', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $registry->register(createDashboardSection('catalog', 'Catalog', 10));
    $registry->register(createDashboardSection('content', 'Content', 20));
    $registry->register(createDashboardSection('settings', 'Settings', 30));
    $guard->setUser(createDashboardAdminUser(permissionKeys: ['content.view']));

    createDashboardController($view, $registry, $guard)->index(new Request());

    expect($view->lastData)->toHaveKey('menuItems')
        ->and($view->lastData['menuItems'])->toHaveCount(1)
        ->and($view->lastData['menuItems'][0]->getUrl())->toBe('/admin/content');
});

it('passes an empty list when no section has an accessible item', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $registry->register(createDashboardSection('catalog', 'Catalog', 10));
    $registry->register(createDashboardSection('content', 'Content', 20));
    $guard->setUser(createDashboardAdminUser(permissionKeys: ['settings.view']));

    createDashboardController($view, $registry, $guard)->index(new Request());

    expect($view->lastData)->toHaveKey('menuItems')
        ->and($view->lastData['menuItems'])->toBeEmpty();
});

it('passes no menu items for a user that is not an admin user', function (): void {
    $view = new StubView();
    $registry = new StubSectionRegistry();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);

    $registry->register(createDashboardSection('catalog', 'Catalog'));
    $guard->setUser(new FakeAuthenticatable(id: 9));

    createDashboardController($view, $registry, $guard)->index(new Request());

    expect($view->lastData)->toHaveKey('menuItems')
        ->and($view->lastData['menuItems'])->toBeEmpty();
});

it('passes no widgets for a user that is not an admin user', function (): void {
    $view = new StubView();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $widgetRegistry = new DashboardWidgetRegistry(new Container());

    $widgetRegistry->registerDefinition(new DashboardWidgetDefinition(
        className: StubDashboardWidget::class,
        id: 'stub',
        label: 'Stub',
        permission: '',
        sortOrder: 0,
    ));
    $guard->setUser(new FakeAuthenticatable(id: 9));

    createDashboardController($view, new StubSectionRegistry(), $guard, widgetRegistry: $widgetRegistry)
        ->index(new Request());

    expect($view->lastData)->toHaveKey('widgets')
        ->and($view->lastData['widgets'])->toBeEmpty();
});

it('passes the flash messages to the dashboard and clears them', function (): void {
    $view = new StubView();
    $guard = new FakeGuard(name: 'admin', attemptResult: false);
    $session = new FakeSession();

    $guard->setUser(createDashboardAdminUser(superAdmin: true));
    $session->flash()->add('success', 'Saved.');
    $session->flash()->add('info', 'Heads up.');

    createDashboardController($view, new StubSectionRegistry(), $guard, session: $session)->index(new Request());

    expect($view->lastData)->toHaveKey('flashMessages')
        ->and($view->lastData['flashMessages'])->toBe(['success' => ['Saved.'], 'info' => ['Heads up.']])
        ->and($session->flash()->all())->toBeEmpty();
});
