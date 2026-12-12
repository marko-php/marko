<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Testing\Http\TestClient;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['cache-array', 'filesystem-local'],
    files: [
        ...packageAppModule(
            'PackageApps\\Health\\',
            <<<'MODULE'
                <?php

                declare(strict_types=1);

                use Marko\Health\Registry\HealthCheckRegistry;
                use PackageApps\Health\AppStateCheck;

                return [
                    'boot' => function (
                        HealthCheckRegistry $healthCheckRegistry,
                        AppStateCheck $appStateCheck,
                    ): void {
                        $healthCheckRegistry->register($appStateCheck);
                    },
                ];
                MODULE,
        ),
        'app/package-app/src/AppStateCheck.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Health;

            use Marko\Core\Path\ProjectPaths;
            use Marko\Health\Contracts\HealthCheckInterface;
            use Marko\Health\Value\HealthResult;
            use Marko\Health\Value\HealthStatus;

            readonly class AppStateCheck implements HealthCheckInterface
            {
                public function __construct(
                    private ProjectPaths $projectPaths,
                ) {}

                public function getName(): string
                {
                    return 'app-state';
                }

                public function check(): HealthResult
                {
                    $ready = file_get_contents($this->projectPaths->base . '/storage/app-state.txt') === 'ready';

                    return new HealthResult(
                        name: $this->getName(),
                        status: $ready ? HealthStatus::Healthy : HealthStatus::Unhealthy,
                        message: $ready ? 'The app state is ready' : 'The app state is broken',
                        metadata: [],
                        duration: 0.0,
                    );
                }
            }
            PHP,
        'config/health.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Health\Checks\CacheHealthCheck;
            use Marko\Health\Checks\FilesystemHealthCheck;

            return [
                'checks' => [
                    CacheHealthCheck::class,
                    FilesystemHealthCheck::class,
                ],
            ];
            PHP,
    ],
    use: function (Application $app): void {
        $stateFile = getcwd() . '/storage/app-state.txt';
        $client = TestClient::forApplication($app);
        $check = static function () use ($client): array {
            $response = $client->get('/health');

            return [
                'status' => $response->status(),
                'body' => $response->json(),
            ];
        };
        $names = static fn (array $body): array => array_column($body['checks'], 'name');
        $statuses = static fn (array $body): array => array_column($body['checks'], 'status', 'name');
        $messages = static fn (array $body): array => array_column($body['checks'], 'message', 'name');

        file_put_contents($stateFile, 'ready');
        $healthy = $check();

        file_put_contents($stateFile, 'broken');
        $unhealthy = $check();

        // Configured checks run first, then the one registered in the boot callback
        expect($healthy['status'])->toBe(200)
            ->and($healthy['body']['status'])->toBe('healthy')
            ->and($names($healthy['body']))->toBe(['cache', 'filesystem', 'app-state'])
            ->and($statuses($healthy['body']))->toBe([
                'cache' => 'healthy',
                'filesystem' => 'healthy',
                'app-state' => 'healthy',
            ])
            ->and($unhealthy['status'])->toBe(503)
            ->and($unhealthy['body']['status'])->toBe('unhealthy')
            ->and($statuses($unhealthy['body']))->toBe([
                'cache' => 'healthy',
                'filesystem' => 'healthy',
                'app-state' => 'unhealthy',
            ])
            ->and($messages($healthy['body'])['app-state'])->toBe('The app state is ready')
            ->and($messages($unhealthy['body'])['app-state'])->toBe('The app state is broken')
            // The filesystem check cleans up after its own write
            ->and(file_exists(getcwd() . '/storage/.health_check_temp'))->toBeFalse();
    },
);
