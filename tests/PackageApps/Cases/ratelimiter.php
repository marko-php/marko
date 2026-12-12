<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Routing\Http\Response;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['cache-file'],
    env: ['ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))],
    files: [
        ...packageAppModule('PackageApps\\RateLimiter\\'),
        'app/package-app/src/LimitedController.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\RateLimiter;

            use Marko\RateLimiter\Attributes\RateLimit;
            use Marko\RateLimiter\Middleware\RateLimitMiddleware;
            use Marko\Routing\Attributes\Get;
            use Marko\Routing\Attributes\Middleware;
            use Marko\Routing\Http\Response;

            class LimitedController
            {
                #[Get('/limited')]
                #[Middleware(RateLimitMiddleware::class)]
                #[RateLimit(maxAttempts: 2, decaySeconds: 60)]
                public function index(): Response
                {
                    return new Response('OK');
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $send = static fn (string $address): Response => $app->router->handle(integrationRequest(
            'GET',
            '/limited',
            server: ['REMOTE_ADDR' => $address],
        ));

        $first = $send('203.0.113.7');
        $second = $send('203.0.113.7');
        $third = $send('203.0.113.7');
        $otherClient = $send('203.0.113.8');

        expect($first->statusCode())->toBe(200)
            ->and($first->headers()['X-RateLimit-Limit'])->toBe('2')
            ->and($first->headers()['X-RateLimit-Remaining'])->toBe('1')
            ->and($second->statusCode())->toBe(200)
            ->and($second->headers()['X-RateLimit-Remaining'])->toBe('0')
            ->and($third->statusCode())->toBe(429)
            ->and((int) $third->headers()['Retry-After'])->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
            ->and($otherClient->statusCode())->toBe(200);
    },
);
