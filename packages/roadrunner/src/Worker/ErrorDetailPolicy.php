<?php

declare(strict_types=1);

namespace Marko\Roadrunner\Worker;

use Marko\Core\Application;
use Marko\Core\Environment\AppEnvironment;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Decides whether a 500 response from the worker includes the exception and
 * its trace, by asking the same AppEnvironment the rest of the framework asks.
 */
readonly class ErrorDetailPolicy
{
    public function __construct(
        private AppEnvironment $appEnvironment,
    ) {}

    /**
     * @throws ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public static function forApplication(
        Application $app,
    ): self {
        return new self($app->container->get(AppEnvironment::class));
    }

    public function showsDetails(): bool
    {
        return $this->appEnvironment->isDevelopment();
    }
}
