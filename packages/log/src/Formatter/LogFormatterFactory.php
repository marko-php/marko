<?php

declare(strict_types=1);

namespace Marko\Log\Formatter;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\ContainerInterface;
use Marko\Log\Config\LogConfig;
use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\Exceptions\InvalidLogConfigException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Chooses the formatter named in 'log.formatter' ('line' or 'json'). The container builds it,
 * so a Preference applies and module.php supplies the configured values.
 */
readonly class LogFormatterFactory
{
    public function __construct(
        private LogConfig $config,
        private ContainerInterface $container,
    ) {}

    /**
     * @throws ConfigNotFoundException|InvalidLogConfigException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function create(): LogFormatterInterface
    {
        $formatter = $this->config->formatter();

        return match ($formatter) {
            'line' => $this->container->get(LineFormatter::class),
            'json' => $this->container->get(JsonFormatter::class),
            default => throw InvalidLogConfigException::unknownFormatter($formatter),
        };
    }
}
