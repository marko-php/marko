<?php

declare(strict_types=1);

namespace Marko\Config\Exceptions;

use Marko\Core\Environment\EnvironmentVariables;
use Marko\Core\Exceptions\MarkoException;
use Throwable;

class ConfigException extends MarkoException
{
    public function __construct(
        string $message,
        string $context = '',
        string $suggestion = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            message: $message,
            context: $context,
            suggestion: $suggestion,
            code: $code,
            previous: $previous,
        );
    }

    public static function requestHeaderName(
        string $name,
    ): self {
        $renamed = substr($name, strlen(EnvironmentVariables::REQUEST_HEADER_PREFIX));

        return new self(
            message: "Environment variable \"$name\" cannot be read: names starting with HTTP_ are not allowed",
            context: 'Under CGI, PHP-FPM and mod_php, request headers become HTTP_* variables, so a client could set this value',
            suggestion: "Rename the variable to \"$renamed\" (without the HTTP_ prefix) in the config file and in the environment",
        );
    }
}
