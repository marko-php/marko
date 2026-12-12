<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Tests\Feature;

use Marko\Admin\AdminSectionRegistry;
use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\PermissionRegistry;
use Marko\AdminPanel\Menu\AdminMenuBuilder;
use Marko\AdminPanel\Menu\AdminMenuBuilderInterface;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModuleRepository;
use Marko\Core\Module\ModuleRepositoryInterface;
use ReflectionClass;

/*
 * A role holding only a wildcard permission sees the dashboard sections it covers,
 * through the real module.php wiring of marko/admin, marko/admin-auth and marko/admin-panel.
 */

/**
 * The real module.php of the package that declares the given class, as a manifest.
 *
 * @param int $levelsToPackageRoot How many directories separate the class file from the package root
 */
function wildcardDashboardPackageModule(
    string $name,
    string $classInPackage,
    int $levelsToPackageRoot,
): ModuleManifest {
    $path = dirname((string) new ReflectionClass($classInPackage)->getFileName(), $levelsToPackageRoot);
    $module = require $path . '/module.php';

    return new ModuleManifest(
        name: $name,
        version: '1.0.0',
        bindings: $module['bindings'] ?? [],
        singletons: $module['singletons'] ?? [],
        path: $path,
        boot: $module['boot'] ?? null,
        discovery: $module['discovery'] ?? [],
    );
}

/**
 * A fresh app module whose src/ declares a catalog section and an orders section.
 */
function wildcardDashboardAppModule(): ModuleManifest
{
    $path = sys_get_temp_dir() . '/marko-wildcard-dashboard-' . bin2hex(random_bytes(8));
    mkdir($path . '/src', 0755, true);
    file_put_contents($path . '/src/CatalogSection.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\WildcardDashboard;

use Marko\Admin\Attributes\AdminSection;
use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\MenuItem;

#[AdminSection(id: 'catalog', label: 'Catalog', icon: 'box', sortOrder: 10)]
class CatalogSection implements AdminSectionInterface
{
    public function getId(): string { return 'catalog'; }
    public function getLabel(): string { return 'Catalog'; }
    public function getIcon(): string { return 'box'; }
    public function getSortOrder(): int { return 10; }

    public function getMenuItems(): array
    {
        return [
            new MenuItem(
                id: 'products',
                label: 'Products',
                url: '/admin/catalog/products',
                permission: 'catalog.products.view',
            ),
        ];
    }
}
PHP);
    file_put_contents($path . '/src/OrdersSection.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\WildcardDashboard;

use Marko\Admin\Attributes\AdminSection;
use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\MenuItem;

#[AdminSection(id: 'orders', label: 'Orders', icon: 'cart', sortOrder: 20)]
class OrdersSection implements AdminSectionInterface
{
    public function getId(): string { return 'orders'; }
    public function getLabel(): string { return 'Orders'; }
    public function getIcon(): string { return 'cart'; }
    public function getSortOrder(): int { return 20; }

    public function getMenuItems(): array
    {
        return [
            new MenuItem(
                id: 'list',
                label: 'Orders',
                url: '/admin/orders',
                permission: 'orders.view',
            ),
        ];
    }
}
PHP);

    return new ModuleManifest(
        name: 'app/wildcard-dashboard',
        version: '1.0.0',
        path: $path,
    );
}

function removeWildcardDashboardDirectory(
    string $path,
): void {
    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) as $item) {
        if (
            $item === '.'
            || $item === '..'
        ) {
            continue;
        }

        $child = "$path/$item";
        is_dir($child) ? removeWildcardDashboardDirectory($child) : unlink($child);
    }

    rmdir($path);
}

it('lists a dashboard section for a user whose only permission is a wildcard covering it', function (): void {
    $appModule = wildcardDashboardAppModule();
    $modules = [
        wildcardDashboardPackageModule('marko/admin', AdminSectionRegistry::class, 2),
        wildcardDashboardPackageModule('marko/admin-auth', PermissionRegistry::class, 2),
        wildcardDashboardPackageModule('marko/admin-panel', AdminMenuBuilder::class, 3),
        $appModule,
    ];

    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(CachedDiscovery::class, new CachedDiscovery());
    $container->instance(ModuleRepositoryInterface::class, new ModuleRepository($modules));

    $bindingRegistry = new BindingRegistry($container);

    foreach ($modules as $module) {
        $bindingRegistry->registerModule($module);
    }

    $user = new AdminUser();
    $user->setRoles([], ['catalog.*']);

    try {
        foreach ($modules as $module) {
            if ($module->boot !== null) {
                $container->call($module->boot);
            }
        }

        $sections = $container->get(AdminMenuBuilderInterface::class)->buildDashboardSections($user);
    } finally {
        removeWildcardDashboardDirectory($appModule->path);
    }

    expect(array_map(static fn (AdminSectionInterface $section): string => $section->getId(), $sections))
        ->toBe(['catalog']);
});
