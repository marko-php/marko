<?php

declare(strict_types=1);

use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Entity\Permission;
use Marko\AdminAuth\Entity\Role;
use Marko\AdminAuth\Repository\AdminUserRepositoryInterface;
use Marko\AdminAuth\Repository\PermissionRepositoryInterface;
use Marko\AdminAuth\Repository\RoleRepositoryInterface;
use Marko\Authentication\AuthManager;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['database-sqlite', 'session-file', 'cache-array', 'hashing'],
    env: ['BCRYPT_COST' => '4'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['driver' => 'sqlite', 'database' => 'storage/admin-auth.sqlite'];
            PHP,
        ...packageAppModule('PackageApps\\AdminAuth\\'),
        'app/package-app/src/ReportsSection.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AdminAuth;

            use Marko\Admin\Attributes\AdminPermission;
            use Marko\Admin\Attributes\AdminSection;
            use Marko\Admin\Contracts\AdminSectionInterface;

            #[AdminSection(id: 'reports', label: 'Reports')]
            #[AdminPermission(id: 'reports.view', label: 'View reports')]
            #[AdminPermission(id: 'reports.export', label: 'Export reports')]
            #[AdminPermission(id: 'billing.view', label: 'View billing')]
            class ReportsSection implements AdminSectionInterface
            {
                public function getId(): string
                {
                    return 'reports';
                }

                public function getLabel(): string
                {
                    return 'Reports';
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
            PHP,
        'app/package-app/src/AdminController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AdminAuth;

            use Marko\AdminAuth\AdminGuardResolver;
            use Marko\AdminAuth\Attributes\RequiresPermission;
            use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Middleware;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;

            readonly class AdminController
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
                    ], remember: true);

                    return Response::html($signedIn ? 'signed in' : 'refused');
                }

                #[Get('/admin/reports/export')]
                #[Middleware(AdminAuthMiddleware::class)]
                #[RequiresPermission(permission: 'reports.export')]
                public function export(): Response
                {
                    return Response::html('exported');
                }

                #[Get('/admin/reports')]
                #[Middleware(AdminAuthMiddleware::class)]
                public function reports(): Response
                {
                    return Response::html('reports');
                }

                #[Get('/admin/billing')]
                #[Middleware(AdminAuthMiddleware::class)]
                #[RequiresPermission(permission: 'billing.view')]
                public function billing(): Response
                {
                    return Response::html('billing');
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

        $stored = array_map(
            fn (Permission $permission): string => $permission->key,
            $permissions->findAll()->toArray(),
        );
        sort($stored);

        // A wildcard grant is written by hand: #[AdminPermission] never registers one
        $wildcard = new Permission();
        $wildcard->key = 'reports.*';
        $wildcard->label = 'Everything in reports';
        $wildcard->group = 'reports';
        $permissions->save($wildcard);

        $analyst = new Role();
        $analyst->name = 'Analyst';
        $analyst->slug = 'analyst';
        $roles->save($analyst);
        $roles->syncPermissions($analyst->id, [$wildcard->id]);

        $admin = new AdminUser();
        $admin->email = 'Ada@Example.com';
        $admin->password = $hasher->hash('correct horse');
        $admin->name = 'Ada';
        $users->save($admin);
        $users->syncRoles($admin->id, [$analyst->id]);

        $client = TestClient::forApplication($app);
        $guest = $client->get('/admin/reports');
        $refused = $client->post('/package-app/sign-in', ['email' => 'ada@example.com', 'password' => 'wrong']);
        $signedIn = $client->post(
            '/package-app/sign-in',
            ['email' => 'ada@example.com', 'password' => 'correct horse'],
        );
        $granted = $client->get('/admin/reports/export');
        $denied = $client->get('/admin/billing');

        $guard = $app->container->get(AuthManager::class)->guard('admin');

        // Remember-me issues one device token, and the reset tokens go to their own table (both come from
        // marko/authentication-database, which marko/admin-auth requires)
        $connection = $app->container->get(ConnectionInterface::class);
        $deviceTokens = $connection->query('SELECT guard, user_id FROM remember_tokens');
        $resetTokens = $connection->query('SELECT user_id FROM password_reset_tokens');

        expect($sync['exitCode'])->toBe(0)
            ->and($sync['output'])->toContain('Synced 3 registered permission(s): 3 created')
            ->and($stored)->toBe(['billing.view', 'reports.export', 'reports.view'])
            ->and($guest->status())->toBe(302)
            ->and($refused->body())->toBe('refused')
            ->and($signedIn->body())->toBe('signed in')
            ->and($deviceTokens)->toBe([['guard' => 'admin', 'user_id' => (string) $admin->id]])
            ->and($resetTokens)->toBeEmpty()
            ->and($guard->check())->toBeTrue()
            ->and($guard->user()->getEmail())->toBe('ada@example.com')
            ->and($guard->user()->hasPermission('reports.view'))->toBeTrue()
            ->and($guard->user()->hasPermission('billing.view'))->toBeFalse()
            ->and($granted->status())->toBe(200)
            ->and($granted->body())->toBe('exported')
            ->and($denied->status())->toBe(403);
    },
);
