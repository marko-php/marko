<?php

declare(strict_types=1);

namespace Marko\Log;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Container\ContainerInterface;
use Marko\Log\Config\LogConfig;
use Marko\Log\Contracts\LogHandlerInterface;
use Marko\Log\Exceptions\InsecureLogPathException;
use Marko\Log\Exceptions\InvalidLogConfigException;
use Marko\Log\Exceptions\NoDriverException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Resolves the handlers named in 'log.handlers' for the Logger. Each handler class is resolved
 * from the container, so a handler package wires its own construction and Preferences apply.
 */
readonly class LoggerFactory
{
    public function __construct(
        private LogConfig $config,
        private ContainerInterface $container,
    ) {}

    /**
     * @return list<LogHandlerInterface>
     * @throws ConfigNotFoundException|InsecureLogPathException|InvalidLogConfigException|NoDriverException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function handlers(): array
    {
        $handlers = [];

        foreach ($this->config->handlers() as $class) {
            $handlers[] = $this->container->get($class);
        }

        return $handlers;
    }
}
