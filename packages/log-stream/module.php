<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Log\Stream\Handler\StreamLogHandler;
use Marko\Log\Stream\Handler\StreamLogHandlerFactory;

return [
    // marko/log binds LoggerInterface and resolves this handler when 'stream' is in 'log.handlers'.
    'arguments' => [
        StreamLogHandler::class => [
            'stream' => fn (ContainerInterface $container): mixed => $container->get(
                StreamLogHandlerFactory::class,
            )->open(),
            'name' => fn (ContainerInterface $container): string => $container
                ->get(ConfigRepositoryInterface::class)
                ->getString('log.stream.target'),
        ],
    ],
];
