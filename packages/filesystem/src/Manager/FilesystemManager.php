<?php

declare(strict_types=1);

namespace Marko\Filesystem\Manager;

use JsonException;
use Marko\Core\Container\ContainerInterface;
use Marko\Filesystem\Config\FilesystemConfig;
use Marko\Filesystem\Contracts\DiskCapabilityFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemDriverFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Discovery\DriverRegistry;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\UnsupportedFilesystemFeatureException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

class FilesystemManager implements FilesystemManagerInterface
{
    /**
     * @var array<string, FilesystemInterface>
     */
    private array $disks = [];

    /**
     * @var array<string, array<string, object>>
     */
    private array $capabilities = [];

    /**
     * @var array<string, true>
     */
    private array $replacedDisks = [];

    public function __construct(
        private readonly FilesystemConfig $config,
        private readonly DriverRegistry $driverRegistry,
        private readonly ContainerInterface $container,
    ) {}

    /**
     * @throws FilesystemException|JsonException
     */
    public function disk(
        ?string $name = null,
    ): FilesystemInterface {
        $name ??= $this->config->defaultDisk();

        if (!isset($this->disks[$name])) {
            $diskConfig = $this->config->getDisk($name);
            $this->disks[$name] = $this->createDisk($diskConfig);
        }

        return $this->disks[$name];
    }

    /**
     * Put a disk instance in place for a disk name (the default disk when null), replacing any
     * disk already built for it. disk($name) returns this instance from now on.
     *
     * The default disk is stored under its configured name, so useDisk(null, ...) and
     * useDisk('<default name>', ...) replace the same entry.
     */
    public function useDisk(
        ?string $name,
        FilesystemInterface $disk,
    ): void {
        $name ??= $this->config->defaultDisk();

        $this->disks[$name] = $disk;
        $this->replacedDisks[$name] = true;
    }

    /**
     * @template T of object
     * @param class-string<T> $capability
     * @return T
     * @throws UnsupportedFilesystemFeatureException|FilesystemException|JsonException
     */
    public function capability(
        string $capability,
        ?string $disk = null,
    ): object {
        $diskInstance = $this->disk($disk);

        if ($diskInstance instanceof $capability) {
            return $diskInstance;
        }

        $name = $disk ?? $this->config->defaultDisk();

        if (isset($this->replacedDisks[$name])) {
            throw UnsupportedFilesystemFeatureException::capability($capability, $name, $diskInstance::class);
        }

        if (isset($this->capabilities[$name][$capability])) {
            return $this->capabilities[$name][$capability];
        }

        $diskConfig = $this->config->getDisk($name);
        $factory = $this->driverFactory($diskConfig);

        if ($factory instanceof DiskCapabilityFactoryInterface) {
            $object = $factory->createCapability($capability, $name, $diskInstance, $diskConfig);

            if (
                $object !== null
                && !($object instanceof $capability)
            ) {
                throw new FilesystemException(
                    message: 'Driver factory ' . $factory::class . ' returned ' . $object::class . " for $capability, which does not implement it",
                    context: "While asking disk '$name' for $capability",
                    suggestion: 'Return an object that implements the requested capability, or null when the driver does not have it',
                );
            }

            if ($object !== null) {
                return $this->capabilities[$name][$capability] = $object;
            }
        }

        throw UnsupportedFilesystemFeatureException::capability($capability, $name, (string) $diskConfig['driver']);
    }

    /**
     * @param array<string, mixed> $config
     * @throws FilesystemException|JsonException
     */
    private function createDisk(
        array $config,
    ): FilesystemInterface {
        return $this->driverFactory($config)->create($config);
    }

    /**
     * @param array<string, mixed> $config
     * @throws FilesystemException|JsonException
     */
    private function driverFactory(
        array $config,
    ): FilesystemDriverFactoryInterface {
        $driver = $config['driver'] ?? throw new FilesystemException(
            message: 'Missing driver in disk config',
            context: json_encode($config, JSON_THROW_ON_ERROR),
            suggestion: 'Add a "driver" key to your disk configuration',
        );

        $factoryClass = $this->driverRegistry->get($driver);

        try {
            return $this->container->get($factoryClass);
        } catch (NotFoundExceptionInterface|ContainerExceptionInterface $e) {
            throw new FilesystemException(
                message: "Failed to create filesystem factory: $factoryClass",
                context: $e->getMessage(),
                suggestion: 'Ensure the driver package is installed and the factory class exists',
            );
        }
    }
}
