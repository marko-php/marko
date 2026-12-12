<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Http\Contracts\HttpClientInterface;
use Marko\Http\HttpResponse;
use Marko\Testing\Fake\FakeHttpClient;
use Marko\Tests\PackageApps\PackageCase;
use Marko\Webhook\Contracts\WebhookAttemptRepositoryInterface;
use Marko\Webhook\Entity\WebhookAttempt;
use Marko\Webhook\Sending\WebhookQueue;
use Marko\Webhook\Value\WebhookPayload;

return new PackageCase(
    with: ['database-sqlite', 'queue-database', 'log-file', 'encryption-openssl', 'http-guzzle'],
    env: ['ENCRYPTION_KEY' => base64_encode(str_repeat('k', 32))],
    files: [
        'config/database.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'driver' => 'sqlite',
                'database' => 'storage/database.sqlite',
            ];
            PHP,
    ],
    use: function (Application $app): void {
        migratePackageApp($app);

        $url = 'https://93.184.215.14/hooks';
        $http = new FakeHttpClient();
        $http->stub($url, new HttpResponse(200, 'received'));
        $app->container->instance(HttpClientInterface::class, $http);

        $queue = $app->container->get(WebhookQueue::class);
        $repository = $app->container->get(WebhookAttemptRepositoryInterface::class);
        $connection = $app->container->get(ConnectionInterface::class);

        $queue->push(new WebhookPayload(
            url: $url,
            event: 'order.created',
            data: ['id' => 7],
            secret: 'my-signing-secret',
        ));
        $worked = runIntegrationCommand($app, 'queue:work', ['--once']);
        $delivered = $repository->findBy(['event' => 'order.created'])->toArray();

        expect($worked['exitCode'])->toBe(0, $worked['output'])
            ->and($http->requests)->toHaveCount(1)
            ->and($http->requests[0]->url)->toBe($url)
            ->and($http->requests[0]->header('X-Webhook-Id'))->not->toBeEmpty()
            ->and($http->requests[0]->header('X-Webhook-Signature'))->not->toBeEmpty()
            ->and($delivered)->toHaveCount(1)
            ->and($delivered[0])->toBeInstanceOf(WebhookAttempt::class)
            ->and($delivered[0]->webhookUrl)->toBe($url)
            ->and($delivered[0]->statusCode)->toBe(200)
            ->and($delivered[0]->responseBody)->toBe('received')
            ->and($connection->query('SELECT id FROM jobs'))->toBeEmpty();

        $queue->push(new WebhookPayload(
            url: 'https://127.0.0.1/hook',
            event: 'order.rejected',
            data: ['id' => 8],
            secret: 'my-signing-secret',
        ));
        $rejected = runIntegrationCommand($app, 'queue:work', ['--once']);
        $failed = $repository->findBy(['event' => 'order.rejected'])->toArray();

        expect($rejected['exitCode'])->toBe(0, $rejected['output'])
            ->and($http->requests)->toHaveCount(1)
            ->and($failed)->toHaveCount(1)
            ->and($failed[0]->statusCode)->toBeNull()
            ->and($failed[0]->errorMessage)->toContain('loopback')
            ->and($connection->query('SELECT id FROM jobs'))->toBeEmpty();
    },
);
