<?php

declare(strict_types=1);

use Marko\AdminAuth\Entity\AdminUser;
use Marko\AdminAuth\Repository\AdminUserRepositoryInterface;
use Marko\Authentication\Contracts\PasswordHasherInterface;
use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;
use Marko\View\Latte\LatteView;
use Marko\View\TemplateResolverInterface;
use Marko\View\ViewInterface;

return new PackageCase(
    with: ['database-sqlite', 'session-file', 'cache-array', 'hashing', 'forms'],
    env: [
        'BCRYPT_COST' => '4',
    ],
    files: [
        'config/forms.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['csrf_expired' => ['redirect' => true]];
            PHP,
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['driver' => 'sqlite', 'database' => 'storage/admin-panel-latte.sqlite'];
            PHP,
        ...packageAppModule('PackageApps\\AdminPanelLatte\\'),
        'app/package-app/src/FlashController.php' => <<<'CODE'
            <?php

            declare(strict_types=1);

            namespace PackageApps\AdminPanelLatte;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use Marko\Session\Contracts\SessionInterface;

            readonly class FlashController
            {
                public function __construct(
                    private SessionInterface $session,
                ) {}

                #[Get('/flash-then-dashboard')]
                public function flash(): Response
                {
                    $this->session->flash()->add('success', 'Saved <b>it</b>.');
                    $this->session->flash()->add('info', 'Heads up.');

                    return Response::redirect('/admin');
                }
            }
            CODE,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $resolver = $app->container->get(TemplateResolverInterface::class);
        $client = TestClient::forApplication($app);
        $login = $client->get('/admin/login');
        preg_match('/name="_token" value="([^"]+)"/', $login->body(), $matches);
        $token = html_entity_decode($matches[1] ?? '');
        $refused = $client->post('/admin/login', [
            '_token' => $token,
            'email' => 'nobody@example.com',
            'password' => 'wrong',
        ]);

        expect($app->container->get(ViewInterface::class))->toBeInstanceOf(LatteView::class)
            ->and($resolver->resolve('admin-panel::auth/login'))->toEndWith(
                '/admin-panel-latte/resources/views/auth/login.latte',
            )
            ->and($resolver->resolve('admin-panel::dashboard/index'))->toEndWith(
                '/admin-panel-latte/resources/views/dashboard/index.latte',
            )
            ->and($login->status())->toBe(200)
            ->and($login->body())->toContain('<h1>Admin Login</h1>')
            ->and($login->body())->toContain('<form method="post" action="/admin/login">')
            ->and($token)->not->toBe('')
            ->and($login->body())->not->toContain('login-error')
            ->and($refused->status())->toBe(200)
            ->and($refused->body())->toContain(
                '<div class="login-error" role="alert">Invalid email or password.</div>',
            );

        // The token of a session this visitor no longer has.
        $visitor = TestClient::forApplication($app);
        $expired = $visitor->post(
            '/admin/login',
            ['_token' => $token, 'email' => 'nobody@example.com', 'password' => 'wrong'],
            ['Referer' => 'https://localhost/admin/login'],
        );
        $retry = $visitor->get('/admin/login');
        $later = $visitor->get('/admin/login');
        $message = '<div class="login-error" role="alert">Your session expired. Please try again.</div>';

        expect($expired->status())->toBe(303)
            ->and($expired->header('Location'))->toBe('/admin/login')
            ->and(substr_count($retry->body(), $message))->toBe(1)
            ->and($later->body())->not->toContain('login-error');

        $admin = new AdminUser();
        $admin->email = 'ada@example.com';
        $admin->password = $app->container->get(PasswordHasherInterface::class)->hash('correct horse');
        $admin->name = 'Ada';
        $app->container->get(AdminUserRepositoryInterface::class)->save($admin);

        $member = TestClient::forApplication($app);
        preg_match('/name="_token" value="([^"]+)"/', $member->get('/admin/login')->body(), $found);
        $member->post('/admin/login', [
            '_token' => html_entity_decode($found[1] ?? ''),
            'email' => 'ada@example.com',
            'password' => 'correct horse',
        ]);
        $flashed = $member->get('/flash-then-dashboard');
        $shown = $member->get('/admin');
        $reloaded = $member->get('/admin');

        expect($flashed->status())->toBe(302)
            ->and($flashed->header('Location'))->toBe('/admin')
            ->and($shown->status())->toBe(200)
            ->and(substr_count($shown->body(), 'class="flash-message flash-'))->toBe(2)
            ->and($shown->body())->toContain('class="flash-message flash-success" role="alert"')
            ->and($shown->body())->toContain('Saved &lt;b&gt;it&lt;/b&gt;.')
            ->and($shown->body())->toContain('class="flash-message flash-info" role="alert"')
            ->and($shown->body())->toContain('Heads up.')
            ->and($reloaded->status())->toBe(200)
            ->and($reloaded->body())->not->toContain('flash-message');
    },
);
