<?php

declare(strict_types=1);

use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Entity\Role;
use Marko\AdminAuth\Repository\AdminUserRepositoryInterface;
use Marko\AdminAuth\Repository\PermissionRepositoryInterface;
use Marko\AdminAuth\Repository\RoleRepositoryInterface;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: [
        'admin-panel-latte',
        'database-sqlite',
        'session-file',
        'cache-array',
        'hashing',
        'encryption-openssl',
    ],
    env: [
        'BCRYPT_COST' => '4',
        'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
    ],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['driver' => 'sqlite', 'database' => 'storage/admin-panel.sqlite'];
            PHP,
        ...packageAppModule('PackageApps\\AdminPanel\\'),
        'app/package-app/src/CatalogSection.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AdminPanel;

            use Marko\Admin\Attributes\AdminPermission;
            use Marko\Admin\Attributes\AdminSection;
            use Marko\Admin\Contracts\AdminSectionInterface;
            use Marko\Admin\MenuItem;

            #[AdminSection(id: 'catalog', label: 'Catalog', icon: 'box', sortOrder: 20)]
            #[AdminPermission(id: 'catalog.products.view', label: 'View products')]
            class CatalogSection implements AdminSectionInterface
            {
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

                public function getMenuItems(): array
                {
                    return [
                        new MenuItem(
                            id: 'products',
                            label: 'Products',
                            url: '/admin/catalog/products',
                            icon: 'package',
                            sortOrder: 10,
                            permission: 'catalog.products.view',
                        ),
                    ];
                }
            }
            PHP,
        'app/package-app/src/SecretSection.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AdminPanel;

            use Marko\Admin\Attributes\AdminPermission;
            use Marko\Admin\Attributes\AdminSection;
            use Marko\Admin\Contracts\AdminSectionInterface;
            use Marko\Admin\MenuItem;

            #[AdminSection(id: 'secret', label: 'Secret', sortOrder: 30)]
            #[AdminPermission(id: 'secret.view', label: 'View secrets')]
            class SecretSection implements AdminSectionInterface
            {
                public function getId(): string
                {
                    return 'secret';
                }

                public function getLabel(): string
                {
                    return 'Secret';
                }

                public function getIcon(): string
                {
                    return '';
                }

                public function getSortOrder(): int
                {
                    return 30;
                }

                public function getMenuItems(): array
                {
                    return [
                        new MenuItem(
                            id: 'vault',
                            label: 'Vault',
                            url: '/admin/secret/vault',
                            permission: 'secret.view',
                        ),
                    ];
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $sync = runIntegrationCommand($app, 'admin-auth:permissions:sync', ['--no-interaction']);

        $permissions = $app->container->get(PermissionRepositoryInterface::class);
        $roles = $app->container->get(RoleRepositoryInterface::class);
        $users = $app->container->get(AdminUserRepositoryInterface::class);
        $hasher = $app->container->get(PasswordHasherInterface::class);

        $editor = new Role();
        $editor->name = 'Catalog editor';
        $editor->slug = 'catalog-editor';
        $roles->save($editor);
        $roles->syncPermissions($editor->id, [$permissions->findByKey('catalog.products.view')->id]);

        $admin = new AdminUser();
        $admin->email = 'ada@example.com';
        $admin->password = $hasher->hash('correct horse');
        $admin->name = 'Ada';
        $users->save($admin);
        $users->syncRoles($admin->id, [$editor->id]);

        $tokenOf = static function (string $page): string {
            preg_match('/name="_token" value="([^"]+)"/', $page, $matches);

            return html_entity_decode($matches[1] ?? '');
        };

        $client = TestClient::forApplication($app);
        $guest = $client->get('/admin');
        $login = $client->get('/admin/login');
        $token = $tokenOf($login->body());
        $forged = $client->post('/admin/login', [
            '_token' => 'forged',
            'email' => 'ada@example.com',
            'password' => 'correct horse',
        ]);
        $wrong = $client->post('/admin/login', [
            '_token' => $token,
            'email' => 'ada@example.com',
            'password' => 'wrong',
        ]);
        $posted = $client->post('/admin/login', [
            '_token' => $tokenOf($client->get('/admin/login')->body()),
            'email' => 'ada@example.com',
            'password' => 'correct horse',
        ]);
        $dashboard = $client->get((string) $posted->header('Location'));

        expect($sync['exitCode'])->toBe(0)
            ->and($guest->status())->toBe(302)
            ->and($guest->header('Location'))->toBe('/admin/login')
            ->and($login->status())->toBe(200)
            ->and($login->body())->toContain('Admin Login')
            ->and($token)->not->toBe('')
            ->and($forged->status())->toBe(419)
            ->and($wrong->body())->toContain('Invalid email or password.')
            ->and($posted->status())->toBe(302)
            ->and($posted->header('Location'))->toBe('/admin')
            ->and($dashboard->status())->toBe(200)
            ->and($dashboard->body())->toContain('Registered Sections')
            ->and($dashboard->body())->toContain('<strong>Catalog</strong>')
            ->and($dashboard->body())->toContain('<a href="/admin/catalog/products">Products</a>')
            ->and($dashboard->body())->not->toContain('Secret')
            ->and($dashboard->body())->not->toContain('/admin/secret/vault');
    },
);
