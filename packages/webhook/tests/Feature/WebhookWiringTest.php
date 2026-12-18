<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Database\Connection\ConnectionInterface;
use Marko\Http\Contracts\HttpClientInterface;
use Marko\Http\HttpResponse;
use Marko\Testing\Fake\FakeHttpClient;
use Marko\Webhook\Contracts\WebhookAttemptRepositoryInterface;
use Marko\Webhook\Contracts\WebhookReplayGuardInterface;
use Marko\Webhook\Entity\WebhookAttempt;
use Marko\Webhook\Receiving\CacheReplayGuard;
use Marko\Webhook\Repository\WebhookAttemptRepository;
use Marko\Webhook\Sending\WebhookDeliveryService;
use Marko\Webhook\Sending\WebhookQueue;
use Marko\Webhook\Tests\Fixtures\WebhookAttemptHistory;
use Marko\Webhook\Value\WebhookPayload;
use PHPUnit\Framework\Assert;

const WEBHOOK_WIRING_PACKAGES = [
    'core',
    'clock',
    'config',
    'database',
    'database-sqlite',
    'encryption',
    'encryption-openssl',
    'http',
    'log',
    'log-file',
    'queue',
    'queue-database',
    'routing',
    'cache',
    'cache-array',
    'webhook',
];

const WEBHOOK_WIRING_URL = 'https://93.184.215.14/hooks';

/**
 * The application and project of the running test, so afterEach can clean up.
 *
 * @return array{app: ?Application, project: ?string}
 */
function &webhookWiringState(): array
{
    static $state = ['app' => null, 'project' => null];

    return $state;
}

/**
 * Boot a temporary project with the real module.php files. It has no app module unless $appClasses
 * is given, so no binding but the packages' own can answer.
 *
 * @param array<string, string> $appClasses Class name => class body, written into an app module
 * @return array{app: Application, namespace: string}
 */
function bootWebhookWiring(
    array $appClasses = [],
): array {
    $project = createIntegrationProject(WEBHOOK_WIRING_PACKAGES);
    $state = &webhookWiringState();
    $state['project'] = $project;
    $namespace = 'WebhookWiring' . bin2hex(random_bytes(6));

    makeIntegrationDirectory("$project/config");
    file_put_contents(
        "$project/config/database.php",
        '<?php return ' . var_export(['driver' => 'sqlite', 'database' => ':memory:'], true) . ';',
    );
    file_put_contents(
        "$project/config/encryption.php",
        '<?php return ' . var_export(['key' => base64_encode(str_repeat('k', 32))], true) . ';',
    );

    if ($appClasses !== []) {
        makeIntegrationDirectory("$project/app/shop/src");
        file_put_contents(
            "$project/app/shop/composer.json",
            json_encode([
                'name' => 'app/shop',
                'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ], JSON_THROW_ON_ERROR),
        );

        foreach ($appClasses as $name => $body) {
            file_put_contents(
                "$project/app/shop/src/$name.php",
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n$body\n",
            );
        }
    }

    $state['app'] = Application::boot($project);

    return ['app' => $state['app'], 'namespace' => $namespace];
}

/**
 * Boot the project and replace the HTTP client with a fake that answers the webhook URL with 200.
 *
 * @return array{app: Application, http: FakeHttpClient}
 */
function bootWebhookWiringWithFakeHttp(): array
{
    $app = bootWebhookWiring()['app'];
    $http = new FakeHttpClient();
    $http->stub(WEBHOOK_WIRING_URL, new HttpResponse(200, 'received'));
    $app->container->instance(HttpClientInterface::class, $http);

    return ['app' => $app, 'http' => $http];
}

/**
 * Create the tables from the entities, the way an app does in development.
 */
function migrateWebhookWiring(
    Application $app,
): void {
    $result = runIntegrationCommand($app, 'db:migrate', ['--generate', '--no-interaction']);

    Assert::assertSame(0, $result['exitCode'], "db:migrate failed:\n" . $result['output']);
}

/**
 * Push one webhook and run the queue worker once.
 */
function pushAndWorkWebhook(
    Application $app,
    string $url,
): void {
    $app->container->get(WebhookQueue::class)->push(
        new WebhookPayload(url: $url, event: 'order.created', data: ['id' => 7], secret: 'my-signing-secret'),
    );

    $worked = runIntegrationCommand($app, 'queue:work', ['--once']);

    Assert::assertSame(0, $worked['exitCode'], $worked['output']);
}

afterEach(function (): void {
    $state = &webhookWiringState();
    $state['app']?->shutdown();

    if ($state['project'] !== null) {
        removeIntegrationProject($state['project']);
    }

    $state = ['app' => null, 'project' => null];
});

it('resolves WebhookDeliveryService from the booted module', function (): void {
    $app = bootWebhookWiring()['app'];

    expect($app->container->get(WebhookDeliveryService::class))->toBeInstanceOf(WebhookDeliveryService::class);
});

it('binds WebhookAttemptRepositoryInterface to WebhookAttemptRepository', function (): void {
    $app = bootWebhookWiring()['app'];

    expect($app->container->get(WebhookAttemptRepositoryInterface::class))
        ->toBeInstanceOf(WebhookAttemptRepository::class);
});

it('records an attempt when queue:work runs a pushed webhook', function (): void {
    ['app' => $app, 'http' => $http] = bootWebhookWiringWithFakeHttp();
    migrateWebhookWiring($app);
    $connection = $app->container->get(ConnectionInterface::class);

    pushAndWorkWebhook($app, WEBHOOK_WIRING_URL);

    $rows = $connection->query('SELECT * FROM webhook_attempts');

    expect($http->requests)->toHaveCount(1)
        ->and($http->requests[0]->url)->toBe(WEBHOOK_WIRING_URL)
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['webhook_url'])->toBe(WEBHOOK_WIRING_URL)
        ->and($rows[0]['event'])->toBe('order.created')
        ->and((int) $rows[0]['status_code'])->toBe(200)
        ->and($rows[0]['response_body'])->toBe('received')
        ->and((int) $rows[0]['attempt_number'])->toBe(1)
        ->and($connection->query('SELECT id FROM jobs'))->toBeEmpty();
});

it('records a failure when the URL policy rejects the destination', function (): void {
    ['app' => $app, 'http' => $http] = bootWebhookWiringWithFakeHttp();
    migrateWebhookWiring($app);
    $connection = $app->container->get(ConnectionInterface::class);

    pushAndWorkWebhook($app, 'https://127.0.0.1/hook');

    $rows = $connection->query('SELECT * FROM webhook_attempts');

    expect($http->requests)->toBeEmpty()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['webhook_url'])->toBe('https://127.0.0.1/hook')
        ->and($rows[0]['status_code'])->toBeNull()
        ->and($rows[0]['error_message'])->toContain('loopback')
        ->and($connection->query('SELECT id FROM jobs'))->toBeEmpty();
});

it('finds attempts by event through the repository', function (): void {
    $app = bootWebhookWiring()['app'];
    migrateWebhookWiring($app);
    $repository = $app->container->get(WebhookAttemptRepositoryInterface::class);

    $repository->save(new WebhookAttempt(webhookUrl: WEBHOOK_WIRING_URL, event: 'order.created'));
    $repository->save(new WebhookAttempt(webhookUrl: WEBHOOK_WIRING_URL, event: 'order.created', attemptNumber: 2));
    $repository->save(new WebhookAttempt(webhookUrl: WEBHOOK_WIRING_URL, event: 'order.shipped'));

    $found = $repository->findBy(['event' => 'order.created'])->toArray();

    expect($found)->toHaveCount(2)
        ->and($found)->toContainOnlyInstancesOf(WebhookAttempt::class)
        ->and(array_map(fn (WebhookAttempt $attempt): string => $attempt->event, $found))
        ->toBe(['order.created', 'order.created']);
});

it('reads the history for one endpoint and event through the query contract', function (): void {
    $app = bootWebhookWiring()['app'];
    migrateWebhookWiring($app);
    $repository = $app->container->get(WebhookAttemptRepositoryInterface::class);

    $selected = new WebhookAttempt(WEBHOOK_WIRING_URL, 'order.created');
    $repository->save($selected);
    $repository->save(new WebhookAttempt(WEBHOOK_WIRING_URL, 'order.created', 2));
    $repository->save(new WebhookAttempt(WEBHOOK_WIRING_URL, 'order.shipped'));
    $repository->save(new WebhookAttempt('https://example.com/other', 'order.created'));

    $history = new WebhookAttemptHistory($repository);
    $attempts = $history->forSameEndpointAndEvent($selected->id);

    expect(array_column($attempts, 'attemptNumber'))->toEqualCanonicalizing([1, 2]);
});

it('uses the Preference of CacheReplayGuard for WebhookReplayGuardInterface', function (): void {
    ['app' => $app, 'namespace' => $namespace] = bootWebhookWiring([
        'AppReplayGuard' => <<<'PHP'
            use Marko\Core\Attributes\Preference;
            use Marko\Webhook\Receiving\CacheReplayGuard;

            #[Preference(replaces: CacheReplayGuard::class)]
            readonly class AppReplayGuard extends CacheReplayGuard {}
            PHP,
    ]);

    expect($app->container->get(WebhookReplayGuardInterface::class))
        ->toBeInstanceOf($namespace . '\AppReplayGuard')
        ->toBeInstanceOf(CacheReplayGuard::class);
});
