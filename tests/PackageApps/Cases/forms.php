<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['view-latte', 'session-file'],
    files: [
        ...packageAppModule('PackageApps\\Forms\\'),
        'config/forms.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return ['csrf_expired' => ['redirect' => true]];
            PHP,
        'app/package-app/resources/views/register.latte' => <<<'LATTE'
            <form method="post" action="/register">
            {csrf_field()}
            {if $errors->has('_token')}<p class="expired">{$errors->first('_token')}</p>{/if}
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

        // The token of a session this visitor no longer has.
        $visitor = TestClient::forApplication($app);
        $input = ['_token' => $token, 'name' => 'Grace', 'email' => 'grace@example.com', 'password' => 'secret'];
        $expired = $visitor->post('/register', $input, ['Referer' => 'https://localhost/register']);
        $retry = $visitor->get('/register');
        $forged = $visitor->post('/register', $input, ['Referer' => 'https://evil.example/register']);
        $afterForged = $visitor->get('/register');

        expect($expired->status())->toBe(303)
            ->and($expired->header('Location'))->toBe('/register')
            ->and($retry->body())->toContain('<p class="expired">Your session expired. Please try again.</p>')
            ->toContain('<input name="name" value="Grace">')
            ->not->toContain('secret')
            ->and($forged->status())->toBe(303)
            ->and($forged->header('Location'))->toBe('/')
            ->and($afterForged->body())->toContain('<p class="expired">')
            ->not->toContain('Grace');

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
