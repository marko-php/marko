<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Log\Config\LogConfig;
use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\Contracts\LoggerInterface;
use Marko\Log\Formatter\JsonFormatter;
use Marko\Log\Formatter\LineFormatter;
use Marko\Log\Formatter\LogFormatterFactory;
use Marko\Log\Logger;
use Marko\Log\LoggerFactory;
use Marko\Log\LogLevel;
use Marko\Log\LogRetention;

return [
    'bindings' => [
        // One Logger for every driver; handler packages (marko/log-file, marko/log-stream, ...) only add handlers.
        LoggerInterface::class => Logger::class,
        LogFormatterInterface::class => function (ContainerInterface $container): LogFormatterInterface {
            return $container->get(LogFormatterFactory::class)->create();
        },
    ],
    'arguments' => [
        Logger::class => [
            'handlers' => fn (ContainerInterface $container): array => $container->get(
                LoggerFactory::class,
            )->handlers(),
            'channel' => fn (ContainerInterface $container): string => $container->get(LogConfig::class)->channel(),
            'minimumLevel' => fn (ContainerInterface $container): LogLevel => $container->get(
                LogConfig::class,
            )->level(),
        ],
        LogRetention::class => [
            'days' => fn (ContainerInterface $container): int => $container->get(LogConfig::class)->maxFiles(),
        ],
        LineFormatter::class => [
            'format' => fn (ContainerInterface $container): string => $container->get(LogConfig::class)->format(),
            'dateFormat' => fn (ContainerInterface $container): string => $container->get(
                LogConfig::class,
            )->dateFormat(),
            'escapeNewlines' => fn (ContainerInterface $container): bool => $container->get(
                LogConfig::class,
            )->escapeNewlines(),
            'redactKeys' => fn (ContainerInterface $container): array => $container->get(
                LogConfig::class,
            )->redactKeys(),
        ],
        JsonFormatter::class => [
            'redactKeys' => fn (ContainerInterface $container): array => $container->get(
                LogConfig::class,
            )->redactKeys(),
        ],
    ],
];
