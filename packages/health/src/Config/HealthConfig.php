<?php

declare(strict_types=1);

namespace Marko\Health\Config;

use Marko\Config\ConfigRepositoryInterface;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Health\Contracts\HealthCheckInterface;
use Marko\Health\Exceptions\HealthException;

readonly class HealthConfig
{
    public function __construct(
        private ConfigRepositoryInterface $config,
    ) {}

    /**
     * The secret that protects the endpoint, or null when it is public.
     *
     * @throws ConfigNotFoundException|HealthException
     */
    public function getSecret(): ?string
    {
        $secret = $this->config->get('health.secret');

        if (
            $secret === null
            || $secret === ''
        ) {
            return null;
        }

        if (!is_string($secret)) {
            throw HealthException::invalidSecret(get_debug_type($secret));
        }

        return $secret;
    }

    /**
     * The health checks to run, as class names, in config order.
     *
     * @return list<class-string<HealthCheckInterface>>
     * @throws ConfigNotFoundException|HealthException
     */
    public function getChecks(): array
    {
        $checks = $this->config->get('health.checks');

        if (!is_array($checks)) {
            throw HealthException::invalidChecks(get_debug_type($checks));
        }

        if (!array_is_list($checks)) {
            throw HealthException::invalidChecks('keyed array');
        }

        foreach ($checks as $check) {
            if (!is_string($check)) {
                throw HealthException::invalidChecks(get_debug_type($check));
            }

            if (!is_a($check, HealthCheckInterface::class, true)) {
                throw HealthException::invalidCheckClass($check);
            }
        }

        return $checks;
    }
}
