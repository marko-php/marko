<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;
use Marko\View\TemplateResolverInterface;
use Marko\View\Twig\TwigView;
use Marko\View\ViewInterface;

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

            return ['driver' => 'sqlite', 'database' => 'storage/admin-panel-twig.sqlite'];
            PHP,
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

        expect($app->container->get(ViewInterface::class))->toBeInstanceOf(TwigView::class)
            ->and($resolver->resolve('admin-panel::auth/login'))->toEndWith(
                '/admin-panel-twig/resources/views/auth/login.twig',
            )
            ->and($resolver->resolve('admin-panel::dashboard/index'))->toEndWith(
                '/admin-panel-twig/resources/views/dashboard/index.twig',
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
    },
);
