<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['view-latte', 'session-file', 'encryption-openssl'],
    env: ['ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))],
    files: [
        ...packageAppModule('PackageApps\\Forms\\'),
        'app/package-app/resources/views/register.latte' => <<<'LATTE'
            <form method="post" action="/register">
            {csrf_field()}
            <input name="name" value={old('name')}>
            {if $errors->has('name')}<p class="error">{$errors->first('name')}</p>{/if}
            <input name="email" value={old('email')}>
            {if $errors->has('email')}<p class="error">{$errors->first('email')}</p>{/if}
            <input name="password" type="password" value={old('password')}>
            </form>
            LATTE,
        'app/package-app/src/RegisterController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Forms;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Post;
            use Marko\Routing\Http\Request;
            use Marko\Routing\Http\Response;
            use Marko\Validation\Contracts\ValidatorInterface;
            use Marko\View\ViewInterface;

            readonly class RegisterController
            {
                public function __construct(
                    private ViewInterface $view,
                    private ValidatorInterface $validator,
                ) {}

                #[Get('/register')]
                public function show(): Response
                {
                    return $this->view->render('package-app::register');
                }

                #[Post('/register')]
                public function store(
                    Request $request,
                ): Response {
                    $this->validator->validateOrFail($request->post(), [
                        'name' => ['required', 'string', 'max:100'],
                        'email' => ['required', 'email'],
                    ]);

                    return Response::redirect('/welcome', 303);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);

        $form = $client->get('/register');
        preg_match('/name="_token" value="([^"]+)"/', $form->body(), $matches);
        $token = html_entity_decode($matches[1] ?? '');

        $rejected = $client->post(
            '/register',
            [
                '_token' => $token,
                'name' => 'Ada <Lovelace>',
                'email' => 'not-an-email',
                'password' => 'secret',
            ],
            ['Referer' => 'https://localhost/register'],
        );
        $again = $client->get('/register');
        $later = $client->get('/register');

        expect($form->status())->toBe(200)
            ->and($token)->not->toBe('')
            ->and($form->body())->not->toContain('class="error"')
            ->and($rejected->status())->toBe(303)
            ->and($rejected->header('Location'))->toBe('/register')
            ->and($again->status())->toBe(200)
            ->and($again->body())->toContain('<p class="error">The email field must be a valid email address.</p>')
            ->toContain('<input name="name" value="Ada &lt;Lovelace&gt;">')
            ->toContain('<input name="email" value="not-an-email">')
            ->not->toContain('secret')
            ->and($later->body())->not->toContain('class="error"')
            ->toContain('<input name="name">')
            ->not->toContain('Lovelace');
    },
);
