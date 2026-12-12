<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Tests\Feature\DashboardSidebar;

use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Entity\Role;
use Marko\Testing\Http\TestClient;

const SIDEBAR_BASE_PACKAGES = [
    'admin',
    'admin-auth',
    'admin-panel',
    'authentication',
    'cache',
    'cache-array',
    'clock',
    'config',
    'core',
    'database',
    'database-sqlite',
    'encryption',
    'encryption-openssl',
    'ratelimiter',
    'routing',
    'security',
    'session',
    'session-file',
    'validation',
    'view',
];

/**
 * A project in a temp folder with the admin packages symlinked in, plus an app
 * module declaring a catalog section (Products, Prices) and a sales section (Orders).
 *
 * @param array<string> $enginePackages
 * @return string the project base path
 */
function sidebarProject(
    array $enginePackages,
): string {
    $root = dirname(__DIR__, 4);
    $id = bin2hex(random_bytes(6));
    $namespace = "SidebarShop$id";
    $base = sys_get_temp_dir() . "/marko-dashboard-sidebar-$id";
    $src = "$base/app/shop/src";

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    mkdir($src, 0755, true);

    foreach ([...SIDEBAR_BASE_PACKAGES, ...$enginePackages] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    file_put_contents(
        "$base/config/database.php",
        "<?php\n\nreturn ['driver' => 'sqlite', 'database' => ':memory:'];\n",
    );
    file_put_contents(
        "$base/config/encryption.php",
        "<?php\n\nreturn ['key' => " . var_export(base64_encode(random_bytes(32)), true) . "];\n",
    );
    file_put_contents("$base/app/shop/composer.json", json_encode([
        'name' => 'app/shop',
        'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
        'extra' => ['marko' => ['module' => true]],
    ]));
    file_put_contents("$src/CatalogSection.php", sidebarSectionClass(
        namespace: $namespace,
        class: 'CatalogSection',
        id: 'catalog',
        sortOrder: 10,
        items: [
            ['products', 'Products', '/admin/products', 'catalog.products.view'],
            ['prices', 'Prices', '/admin/prices', 'catalog.prices.view'],
        ],
    ));
    file_put_contents("$src/SalesSection.php", sidebarSectionClass(
        namespace: $namespace,
        class: 'SalesSection',
        id: 'sales',
        sortOrder: 20,
        items: [
            ['orders', 'Orders', '/admin/orders', 'sales.orders.view'],
        ],
    ));

    return $base;
}

/**
 * @param array<array{string, string, string, string}> $items id, label, url, permission
 */
function sidebarSectionClass(
    string $namespace,
    string $class,
    string $id,
    int $sortOrder,
    array $items,
): string {
    $permissions = '';
    $menuItems = '';

    foreach ($items as [$itemId, $label, $url, $permission]) {
        $permissions .= "#[AdminPermission(id: '$permission', label: 'View $label')]\n";
        $menuItems .= "            new MenuItem(id: '$itemId', label: '$label', url: '$url', permission: '$permission'),\n";
    }

    return <<<PHP
        <?php

        declare(strict_types=1);

        namespace $namespace;

        use Marko\\Admin\\Attributes\\AdminPermission;
        use Marko\\Admin\\Attributes\\AdminSection;
        use Marko\\Admin\\Contracts\\AdminSectionInterface;
        use Marko\\Admin\\MenuItem;

        #[AdminSection(id: '$id', label: '$class', icon: 'box', sortOrder: $sortOrder)]
        $permissions class $class implements AdminSectionInterface
        {
            public function getId(): string { return '$id'; }
            public function getLabel(): string { return '$class'; }
            public function getIcon(): string { return 'box'; }
            public function getSortOrder(): int { return $sortOrder; }

            public function getMenuItems(): array
            {
                return [
        $menuItems        ];
            }
        }

        PHP;
}

function sidebarAdminUser(): AdminUser
{
    $role = new Role();
    $role->id = 1;
    $role->name = 'Editor';
    $role->slug = 'editor';
    $role->isSuperAdmin = '0';

    $user = new AdminUser();
    $user->id = 5;
    $user->email = 'admin@example.com';
    $user->password = 'hashed';
    $user->name = 'Admin User';
    $user->setRoles(roles: [$role], permissionKeys: ['catalog.products.view', 'sales.orders.view']);

    return $user;
}

function sidebarCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            sidebarCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * @param array<string> $enginePackages
 */
function expectSidebarLinks(
    object $test,
    array $enginePackages,
): void {
    $base = sidebarProject($enginePackages);
    $test->projects[] = $base;

    $response = TestClient::boot($base)->actingAs(sidebarAdminUser(), 'admin')->get('/admin');
    $body = $response->body();

    expect($response->status())->toBe(200)
        ->and($body)->toContain('<a href="/admin/products">Products</a>')
        ->and($body)->toContain('<a href="/admin/orders">Orders</a>')
        ->and(strpos($body, '/admin/products'))->toBeLessThan(strpos($body, '/admin/orders'))
        ->and($body)->not->toContain('/admin/prices');
}

beforeEach(function (): void {
    $this->projects = [];
});

afterEach(function (): void {
    foreach ($this->projects as $base) {
        sidebarCleanup($base);
    }
});

it('renders a sidebar link for each accessible menu item on GET /admin with the Latte templates', function (): void {
    expectSidebarLinks($this, ['view-latte', 'admin-panel-latte']);
});

it('renders a sidebar link for each accessible menu item on GET /admin with the Twig templates', function (): void {
    expectSidebarLinks($this, ['view-twig', 'admin-panel-twig']);
});
