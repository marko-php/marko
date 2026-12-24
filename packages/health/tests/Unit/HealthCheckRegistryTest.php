<?php

declare(strict_types=1);

use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\RequestStateResetter;
use Marko\Health\Config\HealthConfig;
use Marko\Health\Contracts\HealthCheckInterface;
use Marko\Health\Registry\HealthCheckRegistry;
use Marko\Health\Value\HealthResult;
use Marko\Health\Value\HealthStatus;
use Marko\Testing\Fake\FakeConfigRepository;

class ResetCheckDependency {}

readonly class ResetConfiguredCheck implements HealthCheckInterface
{
    public function __construct(
        public ResetCheckDependency $dependency,
    ) {}

    public function getName(): string
    {
        return 'configured';
    }

    public function check(): HealthResult
    {
        return new HealthResult(
            name: 'configured',
            status: HealthStatus::Healthy,
            message: 'All good',
            metadata: [],
            duration: 1.0,
        );
    }
}

function resettableRegistryContainer(): Container
{
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(
        HealthConfig::class,
        new HealthConfig(new FakeConfigRepository(['health.checks' => [ResetConfiguredCheck::class]])),
    );
    $container->singleton(HealthCheckRegistry::class);

    return $container;
}

function registryTestRegistry(): HealthCheckRegistry
{
    return new HealthCheckRegistry(
        new HealthConfig(new FakeConfigRepository(['health.checks' => []])),
        new Container(),
    );
}

it('resolves the configured checks from the container again after a reset', function () {
    $container = resettableRegistryContainer();
    $first = new ResetCheckDependency();
    $second = new ResetCheckDependency();

    $container->instance(ResetCheckDependency::class, $first);
    $registry = $container->get(HealthCheckRegistry::class);
    /** @var ResetConfiguredCheck $check */
    $check = $registry->all()[0];

    expect($check->dependency)->toBe($first);

    $container->instance(ResetCheckDependency::class, $second);
    new RequestStateResetter($container)->reset();
    /** @var ResetConfiguredCheck $rebuiltCheck */
    $rebuiltCheck = $registry->all()[0];

    expect($rebuiltCheck->dependency)->toBe($second);
});

it('keeps registered checks after a reset', function () {
    $container = resettableRegistryContainer();
    $registry = $container->get(HealthCheckRegistry::class);
    $registered = new ResetConfiguredCheck(new ResetCheckDependency());

    $registry->register($registered);
    $registry->all();
    new RequestStateResetter($container)->reset();

    expect($registry->all())->toHaveCount(2)
        ->and($registry->all()[1])->toBe($registered);
});

it('registers health checks in HealthCheckRegistry and retrieves them', function () {
    $registry = registryTestRegistry();

    $check = new class () implements HealthCheckInterface
    {
        public function getName(): string
        {
            return 'test-check';
        }

        public function check(): HealthResult
        {
            return new HealthResult(
                name: 'test-check',
                status: HealthStatus::Healthy,
                message: 'All good',
                metadata: [],
                duration: 1.0,
            );
        }
    };

    $registry->register($check);

    expect($registry->all())->toHaveCount(1)
        ->and($registry->all()[0])->toBeInstanceOf(HealthCheckInterface::class);
});

it('runs all registered checks and returns HealthResult array', function () {
    $registry = registryTestRegistry();

    $check = new class () implements HealthCheckInterface
    {
        public function getName(): string
        {
            return 'db-check';
        }

        public function check(): HealthResult
        {
            return new HealthResult(
                name: 'db-check',
                status: HealthStatus::Healthy,
                message: 'Database OK',
                metadata: ['query_time_ms' => 2.5],
                duration: 2.5,
            );
        }
    };

    $registry->register($check);
    $results = $registry->run();

    expect($results)->toHaveCount(1)
        ->and($results[0])->toBeInstanceOf(HealthResult::class)
        ->and($results[0]->name)->toBe('db-check')
        ->and($results[0]->status)->toBe(HealthStatus::Healthy);
});
