<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\SessionFile\\'),
        'app/package-app/src/ColorController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\SessionFile;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;
            use Marko\Session\Contracts\SessionInterface;

            readonly class ColorController
            {
                public function __construct(
                    private SessionInterface $session,
                ) {}

                #[Get('/remember')]
                public function remember(): Response
                {
                    $this->session->set('color', 'blue');

                    return new Response('remembered');
                }

                #[Get('/recall')]
                public function recall(): Response
                {
                    return new Response((string) $this->session->get('color'));
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);

        $client->get('/remember');
        $files = glob(getcwd() . '/storage/sessions/*') ?: [];
        $recalled = $client->get('/recall');

        expect($files)->toHaveCount(1)
            ->and(basename($files[0]))->toContain($client->cookies()['marko_session'])
            ->and(file_get_contents($files[0]))->toContain('blue')
            ->and($recalled->body())->toBe('blue');
    },
);
