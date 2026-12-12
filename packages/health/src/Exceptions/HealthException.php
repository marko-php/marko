<?php

declare(strict_types=1);

namespace Marko\Health\Exceptions;

use Marko\Core\Exceptions\MarkoException;

class HealthException extends MarkoException
{
    public static function invalidSecret(
        string $type,
    ): self {
        return new self(
            message: "Config key 'health.secret' must be a string or null, $type given.",
            context: 'While reading the secret that protects the /health endpoint.',
            suggestion: "Set 'health.secret' to a string (e.g. from an environment variable) or null to leave the endpoint public.",
        );
    }

    public static function invalidChecks(
        string $type,
    ): self {
        return new self(
            message: "Config key 'health.checks' must be a list of health check class names, $type given.",
            context: 'While reading the health checks to run on the /health endpoint.',
            suggestion: "Set 'health.checks' to a list of class names, e.g. [DatabaseHealthCheck::class].",
        );
    }

    public static function invalidCheckClass(
        string $class,
    ): self {
        return new self(
            message: "'$class' in config key 'health.checks' is not a health check.",
            context: 'While reading the health checks to run on the /health endpoint: the class does not exist or does not implement Marko\Health\Contracts\HealthCheckInterface.',
            suggestion: "List only classes that implement Marko\Health\Contracts\HealthCheckInterface in 'health.checks', or remove the entry.",
        );
    }
}
