<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['session-file', 'encryption-openssl'],
    env: ['ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))],
    files: [
        ...packageAppModule('PackageApps\\Security\\'),
        'app/package-app/src/ContactController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Security;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Response;
            use Marko\Security\Contracts\CsrfTokenManagerInterface;

            readonly class ContactController
            {
                public function __construct(
                    private CsrfTokenManagerInterface $csrfTokenManager,
                ) {}

                #[Get('/contact')]
                public function form(): Response
                {
                    return new Response($this->csrfTokenManager->get());
                }

                #[Post('/contact')]
                public function submit(): Response
                {
                    return new Response('Submitted');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);

        $token = $client->get('/contact')->body();
        $without = $client->post('/contact');
        $wrong = $client->post('/contact', ['_token' => 'not-the-token']);
        $with = $client->post('/contact', ['_token' => $token]);

        expect($token)->not->toBeEmpty()
            ->and($without->status())->toBe(419)
            ->and($wrong->status())->toBe(419)
            ->and($with->status())->toBe(200)
            ->and($with->body())->toBe('Submitted')
            ->and($with->header('X-Content-Type-Options'))->toBe('nosniff')
            ->and($with->header('X-Frame-Options'))->toBe('SAMEORIGIN')
            ->and($with->header('Content-Security-Policy'))->toBe("default-src 'self'")
            ->and($without->header('X-Content-Type-Options'))->toBe('nosniff');
    },
);
