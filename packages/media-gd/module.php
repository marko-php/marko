<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Media\Contracts\ImageProcessorInterface;
use Marko\MediaGd\Driver\GdImageProcessor;

return [
    'bindings' => [
        ImageProcessorInterface::class => GdImageProcessor::class,
    ],
    'arguments' => [
        GdImageProcessor::class => [
            'maxPixels' => fn (ContainerInterface $container): int => $container
                ->get(ConfigRepositoryInterface::class)
                ->getInt(key: 'media-gd.max_pixels'),
            'maxDimension' => fn (ContainerInterface $container): int => $container
                ->get(ConfigRepositoryInterface::class)
                ->getInt(key: 'media-gd.max_dimension'),
        ],
    ],
];
