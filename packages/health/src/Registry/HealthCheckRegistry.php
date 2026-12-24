<?php

declare(strict_types=1);

namespace Marko\Health\Registry;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Health\Config\HealthConfig;
use Marko\Health\Contracts\HealthCheckInterface;
use Marko\Health\Exceptions\HealthException;
use Marko\Health\Value\HealthResult;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

class HealthCheckRegistry implements ResettableInterface
{
    /** @var array<HealthCheckInterface> */
    private array $checks = [];

    /** @var array<HealthCheckInterface>|null */
    private ?array $configuredChecks = null;

    public function __construct(
        private readonly HealthConfig $healthConfig,
        private readonly ContainerInterface $container,
    ) {}

    public function register(
        HealthCheckInterface $check,
    ): void {
        $this->checks[] = $check;
    }

    /**
     * The checks listed in config, then the registered ones.
     *
     * @return array<HealthCheckInterface>
     * @throws ConfigNotFoundException|HealthException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function all(): array
    {
        return [...$this->configuredChecks(), ...$this->checks];
    }

    /**
     * Run all health checks.
     *
     * @return array<HealthResult>
     * @throws ConfigNotFoundException|HealthException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function run(): array
    {
        $results = [];

        foreach ($this->all() as $check) {
            $results[] = $check->check();
        }

        return $results;
    }

    /**
     * Forget the built configured checks, so the next call resolves them from
     * the container again. Checks added with register() stay.
     */
    #[Override]
    public function reset(): void
    {
        $this->configuredChecks = null;
    }

    /**
     * Build the configured checks on first use, so nothing is built at boot.
     *
     * @return array<HealthCheckInterface>
     * @throws ConfigNotFoundException|HealthException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    private function configuredChecks(): array
    {
        if ($this->configuredChecks === null) {
            $checks = [];

            foreach ($this->healthConfig->getChecks() as $class) {
                $checks[] = $this->container->get($class);
            }

            $this->configuredChecks = $checks;
        }

        return $this->configuredChecks;
    }
}
