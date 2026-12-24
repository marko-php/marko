<?php

declare(strict_types=1);

namespace Marko\Filesystem\Local\Upload;

use Marko\Core\Path\ProjectPaths;
use Marko\Core\Support\ErrorCapture;
use Marko\Filesystem\Config\FilesystemConfig;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Path\BackslashPolicy;
use Marko\Filesystem\Path\PathNormalizer;

/**
 * Knows where the state of unfinished uploads lies in relation to the files of a disk.
 *
 * The default disk root, storage, contains the uploads directory, so a file path of the disk
 * could name upload state: it must be neither written to, nor handed out, nor served.
 */
readonly class UploadsLocation
{
    private PathNormalizer $pathNormalizer;

    public function __construct(
        private ProjectPaths $projectPaths,
        private FilesystemConfig $filesystemConfig,
    ) {
        $this->pathNormalizer = new PathNormalizer(BackslashPolicy::Translate);
    }

    /**
     * The normalized path of a file of the disk. The disk root, a path outside the disk and a path
     * inside the uploads directory are refused.
     *
     * @param string $use What the path is for, as the start of a sentence: 'A temporary URL'
     * @throws PathException|FilesystemException
     */
    public function filePath(
        string $diskName,
        string $path,
        string $use,
    ): string {
        $normalized = $this->pathNormalizer->normalize($path);

        if ($normalized === '') {
            throw PathException::invalidPath(path: $path, reason: "$use needs the path of a file, not the disk root");
        }

        if ($this->contains($diskName, $path)) {
            throw PathException::invalidPath(
                path: $path,
                reason: "$use cannot use a path inside the uploads directory of disk '$diskName'",
            );
        }

        return $normalized;
    }

    /**
     * Whether a path of the disk is the uploads directory or inside it. Compared lexically on
     * both sides, so it works before the directories exist.
     *
     * @throws PathException|FilesystemException
     */
    public function contains(
        string $diskName,
        string $path,
    ): bool {
        $normalizedPath = $this->pathNormalizer->normalize($path);
        $config = $this->filesystemConfig->getDisk($diskName);
        $uploadsPath = $config['uploads_path'] ?? null;

        if (
            !is_string($uploadsPath)
            || $uploadsPath === ''
        ) {
            return false;
        }

        $uploads = ProjectPaths::normalize($this->projectPaths->resolve($uploadsPath));
        $file = ProjectPaths::normalize(
            $this->projectPaths->resolve((string) ($config['path'] ?? '')) . '/' . $normalizedPath,
        );

        return $file === $uploads
            || str_starts_with($file, $uploads . '/')
            || $this->liesInside($file, $uploads);
    }

    /**
     * Whether the file, with every symlink resolved, is the uploads directory or inside it.
     * The directories are the same when device and inode are, which also covers letter case.
     */
    private function liesInside(
        string $file,
        string $uploads,
    ): bool {
        $uploadsIdentity = $this->identity($uploads);

        if ($uploadsIdentity === null) {
            return false;
        }

        $probe = $file;
        $resolved = realpath($probe);

        while (
            $resolved === false
            && dirname($probe) !== $probe
        ) {
            $probe = dirname($probe);
            $resolved = realpath($probe);
        }

        while ($resolved !== false) {
            if ($this->identity($resolved) === $uploadsIdentity) {
                return true;
            }

            $parent = dirname($resolved);
            $resolved = $parent === $resolved ? false : $parent;
        }

        return false;
    }

    private function identity(
        string $path,
    ): ?string {
        $stat = ErrorCapture::run($reason, fn (): array|false => stat($path));

        return $stat === false ? null : $stat['dev'] . ':' . $stat['ino'];
    }
}
