<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['database-sqlite'],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
        ...packageAppModule('PackageApps\\SessionDatabase\\'),
        'app/package-app/src/ColorController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\SessionDatabase;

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
        migratePackageApp($app);

        $connection = $app->container->get(ConnectionInterface::class);
        $client = TestClient::forApplication($app);

        $before = $connection->query('SELECT id FROM sessions');
        $client->get('/remember');
        $rows = $connection->query('SELECT id, payload FROM sessions');
        $recalled = $client->get('/recall');

        expect($before)->toBeEmpty()
            ->and($rows)->toHaveCount(1)
            ->and($rows[0]['id'])->toBe($client->cookies()['marko_session'])
            ->and($rows[0]['payload'])->toContain('blue')
            ->and($recalled->body())->toBe('blue');
    },
);
