<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Factory;

use JsonException;
use Marko\Core\Container\ObjectFactoryInterface;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Path\ProjectPaths;
use Marko\Filesystem\Attributes\FilesystemDriver;
use Marko\Filesystem\Contracts\FilesystemDriverFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Local\Filesystem\LocalFilesystem;
use ReflectionException;

#[FilesystemDriver('local')]
class LocalFilesystemFactory implements FilesystemDriverFactoryInterface
{
    public function __construct(
        private ProjectPaths $paths,
        private ObjectFactoryInterface $objectFactory,
    ) {}

    /**
     * Relative disk paths resolve against the project root, never the working
     * directory (FPM, CGI and mod_php run from public/).
     *
     * @param array<string, mixed> $config
     * @throws JsonException|FilesystemException|ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function create(
        array $config,
    ): FilesystemInterface {
        $path = $config['path'] ?? throw new FilesystemException(
            message: 'Missing path in disk configuration',
            context: json_encode($config, JSON_THROW_ON_ERROR),
            suggestion: 'Add a "path" key to your disk configuration',
        );

        $path = $this->paths->resolve($path);

        $isPublic = $config['public'] ?? false;

        return $this->objectFactory->make(LocalFilesystem::class, [
            'basePath' => $path,
            'isPublic' => $isPublic,
        ]);
    }
}
