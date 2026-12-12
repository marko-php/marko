<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Routing\Http\Response;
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
        $preflight = static fn (string $origin): Response => $app->router->handle(integrationRequest(
            'OPTIONS',
            '/ping',
            server: [
                'HTTP_ORIGIN' => $origin,
                'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            ],
        ));

        $allowed = $preflight('https://app.example.com');
        $other = $preflight('https://evil.example.org');
        $actual = $app->router->handle(integrationRequest(
            'GET',
            '/ping',
            server: ['HTTP_ORIGIN' => 'https://app.example.com'],
        ));

        expect($allowed->statusCode())->toBe(204)
            ->and($allowed->headers())->toHaveKey('Access-Control-Allow-Origin', 'https://app.example.com')
            ->and($allowed->headers()['Access-Control-Allow-Methods'])->toContain('POST')
            ->and($allowed->headers())->toHaveKey('Access-Control-Max-Age', '600')
            ->and($other->headers())->not->toHaveKey('Access-Control-Allow-Origin')
            ->and($other->headers())->not->toHaveKey('Access-Control-Allow-Methods')
            ->and($other->headers())->not->toHaveKey('Access-Control-Max-Age')
            ->and($actual->body())->toBe('pong')
            ->and($actual->headers())->toHaveKey('Access-Control-Allow-Origin', 'https://app.example.com');
    },
);
