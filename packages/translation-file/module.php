<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\Core\Path\ProjectPaths;
use Marko\Translation\Contracts\TranslationLoaderInterface;
use Marko\Translation\File\Loader\FileTranslationLoader;
use Marko\Translation\File\Loader\NamespaceRegistry;

return [
    'bindings' => [
        TranslationLoaderInterface::class => FileTranslationLoader::class,
    ],
    'singletons' => [
        TranslationLoaderInterface::class,
        NamespaceRegistry::class,
    ],
    'arguments' => [
        FileTranslationLoader::class => [
            'basePath' => fn (ContainerInterface $container): string => $container->get(ProjectPaths::class)->base,
            'modulePaths' => fn (ContainerInterface $container): array => array_column(
                $container->get(ModuleRepositoryInterface::class)->all(),
                'path',
                'name',
            ),
            'moduleTiers' => fn (ContainerInterface $container): array => array_map(
                fn (ModuleManifest $module): int => new ModulePriority()->tier($module),
                array_column(
                    $container->get(ModuleRepositoryInterface::class)->all(),
                    null,
                    'name',
                ),
            ),
        ],
    ],
];
