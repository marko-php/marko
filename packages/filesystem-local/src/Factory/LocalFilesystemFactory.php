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
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\DiskCapabilityFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemDriverFactoryInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Local\Filesystem\LocalFilesystem;
use Marko\Filesystem\Local\SignedUrl\LocalTemporaryUrls;
use Marko\Filesystem\Local\Upload\LocalDirectUpload;
use Marko\Filesystem\Local\Upload\LocalUploadStore;
use Marko\Routing\Signing\UrlSignerInterface;
use ReflectionException;

#[FilesystemDriver('local')]
class LocalFilesystemFactory implements DiskCapabilityFactoryInterface, FilesystemDriverFactoryInterface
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

    /**
     * @param class-string $capability
     * @param array<string, mixed> $config
     * @throws FilesystemException|ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function createCapability(
        string $capability,
        string $diskName,
        FilesystemInterface $disk,
        array $config,
    ): ?object {
        if (
            $capability !== TemporaryUrlInterface::class
            && $capability !== DirectUploadInterface::class
        ) {
            return null;
        }

        $this->assertSignedUrlsAvailable($diskName, $config, $capability);

        if ($capability === DirectUploadInterface::class) {
            return $this->objectFactory->make(LocalDirectUpload::class, [
                'diskName' => $diskName,
                'disk' => $disk,
                'localUploadStore' => $this->createUploadStore($diskName, $config),
            ]);
        }

        return $this->objectFactory->make(LocalTemporaryUrls::class, ['diskName' => $diskName]);
    }

    /**
     * The store of the unfinished uploads of a disk, shared by the disk and the part route.
     *
     * @param array<string, mixed> $config
     * @throws FilesystemException|ArgumentException|BindingException|CircularDependencyException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function createUploadStore(
        string $diskName,
        array $config,
    ): LocalUploadStore {
        return $this->objectFactory->make(LocalUploadStore::class, [
            'stateDirectory' => $this->stateDirectory($diskName, $config),
        ]);
    }

    /**
     * The directory of the unfinished uploads of a disk: uploads_path with the disk name below it.
     * It must not be served: not inside public/, and not inside the files of a public disk.
     *
     * @param array<string, mixed> $config
     * @throws FilesystemException
     */
    private function stateDirectory(
        string $diskName,
        array $config,
    ): string {
        $uploadsPath = $config['uploads_path'] ?? null;

        if (
            !is_string($uploadsPath)
            || $uploadsPath === ''
        ) {
            throw $this->uploadsPathFailure(
                $diskName,
                "The 'uploads_path' setting of the local disk '$diskName' is missing or is not a path",
                "Add 'uploads_path' => 'storage/uploads' to the disk '$diskName' in config/filesystem.php",
            );
        }

        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/D', $diskName) !== 1) {
            throw $this->uploadsPathFailure(
                $diskName,
                "The disk name '$diskName' is not a plain directory name, so it cannot name the upload directory below 'uploads_path'",
                'Rename the disk in config/filesystem.php to letters, digits, dots, hyphens and underscores',
            );
        }

        $directory = $this->paths->resolve($uploadsPath) . '/' . $diskName;

        if ($this->paths->isInsidePublicDirectory($directory)) {
            throw $this->uploadsPathFailure(
                $diskName,
                "The 'uploads_path' setting of the local disk '$diskName' is inside public/, where the web server would serve it",
                "Set 'uploads_path' to a directory outside public/, for example 'storage/uploads'",
            );
        }

        $root = ProjectPaths::normalize($this->paths->resolve((string) ($config['path'] ?? '')));
        $normalized = ProjectPaths::normalize($directory);

        if (
            ($config['public'] ?? false) === true
            && (
                $normalized === $root
                || str_starts_with($normalized, $root . '/')
            )
        ) {
            throw $this->uploadsPathFailure(
                $diskName,
                "The 'uploads_path' setting of the local disk '$diskName' is inside the root of that public disk, so its files can be served",
                "Set 'uploads_path' to a directory outside the root of the public disk, for example 'storage/uploads'",
            );
        }

        return $directory;
    }

    private function uploadsPathFailure(
        string $diskName,
        string $message,
        string $suggestion,
    ): FilesystemException {
        return new FilesystemException(
            message: $message,
            context: "Direct uploads to the local disk '$diskName' keep the parts they have received below 'uploads_path'",
            suggestion: $suggestion,
        );
    }

    /**
     * @param array<string, mixed> $config
     * @throws FilesystemException
     */
    private function assertSignedUrlsAvailable(
        string $diskName,
        array $config,
        string $capability,
    ): void {
        $use = $capability === DirectUploadInterface::class ? 'direct uploads' : 'temporary URLs';

        if (($config['signed_urls'] ?? false) !== true) {
            throw new FilesystemException(
                message: "Disk '$diskName' does not offer $use",
                context: "The 'signed_urls' setting of the local disk '$diskName' is not true",
                suggestion: "Add 'signed_urls' => true to the disk '$diskName' in config/filesystem.php. All signed URLs of an app share the key routing.signing.key",
            );
        }

        if (!$this->signerInstalled()) {
            throw new FilesystemException(
                message: "Disk '$diskName' needs marko/routing for $use",
                context: 'Signed URLs of a local disk are signed and served by marko/routing, which is not installed',
                suggestion: 'Run: composer require marko/routing',
            );
        }
    }

    /**
     * Whether marko/routing, which owns UrlSignerInterface, is installed.
     */
    protected function signerInstalled(): bool
    {
        return interface_exists(UrlSignerInterface::class);
    }
}
