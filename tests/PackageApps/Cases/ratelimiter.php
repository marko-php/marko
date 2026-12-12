<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Testing\Http\TestResponse;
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
        $client = TestClient::forApplication($app);
        $send = static fn (string $address): TestResponse => $client
            ->withServerVariables(['REMOTE_ADDR' => $address])
            ->get('/limited');

        $first = $send('203.0.113.7');
        $second = $send('203.0.113.7');
        $third = $send('203.0.113.7');
        $otherClient = $send('203.0.113.8');

        expect($first->status())->toBe(200)
            ->and($first->header('X-RateLimit-Limit'))->toBe('2')
            ->and($first->header('X-RateLimit-Remaining'))->toBe('1')
            ->and($second->status())->toBe(200)
            ->and($second->header('X-RateLimit-Remaining'))->toBe('0')
            ->and($third->status())->toBe(429)
            ->and((int) $third->header('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
            ->and($otherClient->status())->toBe(200);
    },
);
