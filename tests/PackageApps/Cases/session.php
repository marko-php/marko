<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['session-file'],
    files: [
        ...packageAppModule('PackageApps\\Session\\'),
        'app/package-app/src/SessionController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Session;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use Marko\Session\Contracts\FlashDataInterface;
            use Marko\Session\Contracts\MessageResponderInterface;
            use Marko\Session\Contracts\SessionInterface;

            readonly class SessionController
            {
                public function __construct(
                    private SessionInterface $session,
                    private FlashDataInterface $flashData,
                    private MessageResponderInterface $messageResponder,
                ) {}

                #[Get('/save')]
                public function save(): Response
                {
                    return $this->messageResponder->message('notice', 'Saved.', 'session.read');
                }

                #[Get('/store')]
                public function store(): Response
                {
                    $this->session->set('name', 'Marko');
                    $this->session->flash()->add('notice', 'Saved.');
                    $this->flashData->put('import', ['rows' => 120]);

                    return new Response('stored');
                }

                #[Get('/read', name: 'session.read')]
                public function read(): Response
                {
                    return Response::json([
                        'name' => $this->session->get('name'),
                        'notices' => $this->session->flash()->get('notice'),
                        'import' => $this->flashData->get('import'),
                    ]);
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);

        $store = $client->get('/store');
        $second = $client->get('/read')->json();
        $third = $client->get('/read')->json();

        expect($store->body())->toBe('stored')
            ->and($client->cookies())->toHaveKey('marko_session')
            ->and($second)->toBe([
                'name' => 'Marko',
                'notices' => ['Saved.'],
                'import' => ['rows' => 120],
            ])
            ->and($third)->toBe([
                'name' => 'Marko',
                'notices' => [],
                'import' => null,
            ]);

        $client->get('/save')->assertRedirect('/read');
        $afterRedirect = $client->get('/read')->json();
        $json = $client->withHeader('Accept', 'application/json')->get('/save');
        $afterJson = $client->get('/read')->json();

        expect($afterRedirect['notices'])->toBe(['Saved.'])
            ->and($json->status())->toBe(200)
            ->and($json->json())->toBe(['message' => 'Saved.'])
            ->and($afterJson['notices'])->toBeEmpty();
    },
);
