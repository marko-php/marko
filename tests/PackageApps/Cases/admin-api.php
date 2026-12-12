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
    with: ['database-sqlite', 'session-file', 'cache-array', 'hashing', 'encryption-openssl'],
    env: [
        'BCRYPT_COST' => '4',
        'ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32)),
    ],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['driver' => 'sqlite', 'database' => 'storage/admin-api.sqlite'];
            PHP,
        ...packageAppModule('PackageApps\\AdminApi\\'),
        'app/package-app/src/CatalogSection.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AdminApi;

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

            namespace PackageApps\AdminApi;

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
        'app/package-app/src/SignInController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AdminApi;

            use Marko\AdminAuth\AdminGuardResolver;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class SignInController
            {
                public function __construct(
                    private AdminGuardResolver $adminGuard,
                ) {}

                #[Post('/package-app/sign-in')]
                public function signIn(
                    Request $request,
                ): Response {
                    $signedIn = $this->adminGuard->guard()->attempt([
                        'email' => $request->post('email'),
                        'password' => $request->post('password'),
                    ]);

                    return Response::html($signedIn ? 'signed in' : 'refused');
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

        $client = TestClient::forApplication($app);
        $guest = $client->getJson('/admin/api/v1/sections');
        $signedIn = $client->post(
            '/package-app/sign-in',
            ['email' => 'ada@example.com', 'password' => 'correct horse'],
        );
        $list = $client->getJson('/admin/api/v1/sections');
        $detail = $client->getJson('/admin/api/v1/sections/catalog');
        $hidden = $client->getJson('/admin/api/v1/sections/secret');
        $me = $client->getJson('/admin/api/v1/me');

        expect($sync['exitCode'])->toBe(0)
            ->and($guest->status())->toBe(401)
            ->and($guest->json('message'))->toBe('Unauthorized.')
            ->and($signedIn->body())->toBe('signed in')
            ->and($list->status())->toBe(200)
            ->and($list->json('data'))->toBe([
                ['id' => 'catalog', 'label' => 'Catalog', 'icon' => 'box', 'sort_order' => 20],
            ])
            ->and($detail->json('data.menu_items.0.url'))->toBe('/admin/catalog/products')
            ->and($detail->json('data.menu_items.0.permission'))->toBe('catalog.products.view')
            ->and($hidden->status())->toBe(404)
            ->and($me->json('data.email'))->toBe('ada@example.com')
            ->and($me->json('data.roles.0.slug'))->toBe('catalog-editor')
            ->and($me->json('data.permissions'))->toBe(['catalog.products.view']);
    },
);
