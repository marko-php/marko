<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Testing\Http\TestResponse;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    env: [
        'CORS_ALLOWED_ORIGINS' => 'https://app.example.com',
        'CORS_MAX_AGE' => '600',
    ],
    files: [
        ...packageAppModule('PackageApps\\Cors\\'),
        'app/package-app/src/PingController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Cors;

            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Http\Response;

            class PingController
            {
                #[Get('/ping')]
                public function ping(): Response
                {
                    return new Response('pong');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $client = TestClient::forApplication($app);
        $preflight = static fn (string $origin): TestResponse => $client->options('/ping', headers: [
            'Origin' => $origin,
            'Access-Control-Request-Method' => 'POST',
        ]);

        $allowed = $preflight('https://app.example.com');
        $other = $preflight('https://evil.example.org');
        $actual = $client->get('/ping', headers: ['Origin' => 'https://app.example.com']);

        expect($allowed->status())->toBe(204)
            ->and($allowed->header('Access-Control-Allow-Origin'))->toBe('https://app.example.com')
            ->and($allowed->header('Access-Control-Allow-Methods'))->toContain('POST')
            ->and($allowed->header('Access-Control-Max-Age'))->toBe('600')
            ->and($other->header('Access-Control-Allow-Origin'))->toBeNull()
            ->and($other->header('Access-Control-Allow-Methods'))->toBeNull()
            ->and($other->header('Access-Control-Max-Age'))->toBeNull()
            ->and($actual->body())->toBe('pong')
            ->and($actual->header('Access-Control-Allow-Origin'))->toBe('https://app.example.com');
    },
);
