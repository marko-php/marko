<?php

declare(strict_types=1);

namespace Marko\Filesystem\S3\Filesystem;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use DateTimeImmutable;
use DateTimeInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Filesystem\Contracts\DirectoryListingInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Exceptions\FileNotFoundException;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Path\BackslashPolicy;
use Marko\Filesystem\Path\PathNormalizer;
use Marko\Filesystem\S3\Config\S3Config;
use Marko\Filesystem\Values\DirectoryEntry;
use Marko\Filesystem\Values\DirectoryListing;
use Marko\Filesystem\Values\FileInfo;
use Psr\Http\Message\RequestInterface;
use Throwable;
use Time\Duration;

readonly class S3Filesystem implements FilesystemInterface
{
    /**
     * @var array<string, string>
     */
    private const array MIME_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'bmp' => 'image/bmp',
        'tiff' => 'image/tiff',
        'tif' => 'image/tiff',
        'pdf' => 'application/pdf',
        'html' => 'text/html',
        'htm' => 'text/html',
        'css' => 'text/css',
        'js' => 'application/javascript',
        'json' => 'application/json',
        'xml' => 'application/xml',
        'zip' => 'application/zip',
        'tar' => 'application/x-tar',
        'gz' => 'application/gzip',
        'csv' => 'text/csv',
        'txt' => 'text/plain',
        'mp4' => 'video/mp4',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'webm' => 'video/webm',
        'avi' => 'video/x-msvideo',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'eot' => 'application/vnd.ms-fontobject',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'yaml' => 'text/yaml',
        'yml' => 'text/yaml',
        'md' => 'text/markdown',
    ];

    /**
     * Maximum lifetime of a SigV4 pre-signed URL (7 days).
     */
    private const int MAX_TEMPORARY_URL_EXPIRATION = 604800;

    /**
     * Lifetime of a pre-signed URL when none is given (1 hour).
     */
    private const int DEFAULT_TEMPORARY_URL_EXPIRATION_SECONDS = 3600;

    private PathNormalizer $pathNormalizer;

    public function __construct(
        private S3Client $client,
        private S3Config $config,
    ) {
        // S3 stores '..' and '\\' literally, but S3-compatible gateways and proxies may resolve
        // dot-segments or treat backslashes as separators, breaking prefix isolation.
        $this->pathNormalizer = new PathNormalizer(BackslashPolicy::Reject);
    }

    public function exists(
        string $path,
    ): bool {
        try {
            $this->client->headObject([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
            ]);

            return true;
        } catch (S3Exception) {
            return false;
        }
    }

    public function isFile(
        string $path,
    ): bool {
        try {
            $this->client->headObject([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
            ]);

            return !str_ends_with($path, '/');
        } catch (S3Exception) {
            return false;
        }
    }

    public function isDirectory(
        string $path,
    ): bool {
        $prefix = rtrim($this->prefixPath($path), '/') . '/';

        $result = $this->client->listObjectsV2([
            'Bucket' => $this->config->bucket,
            'Prefix' => $prefix,
            'MaxKeys' => 1,
        ]);

        $keyCount = $result['KeyCount'] ?? 0;

        return $keyCount > 0;
    }

    /**
     * @throws FileNotFoundException|FilesystemException
     */
    public function info(
        string $path,
    ): FileInfo {
        $head = $this->head($path);

        return new FileInfo(
            path: $path,
            size: $head['size'],
            lastModified: $head['lastModified'],
            mimeType: $head['mimeType'],
            isDirectory: str_ends_with($path, '/'),
            visibility: $this->visibilityOrNull($path),
        );
    }

    /**
     * @return array{size: int, lastModified: int, mimeType: string}
     * @throws FileNotFoundException|FilesystemException
     */
    private function head(
        string $path,
    ): array {
        try {
            $result = $this->client->headObject([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
            ]);

            $lastModified = $result['LastModified'];
            $timestamp = $lastModified instanceof DateTimeInterface
                ? $lastModified->getTimestamp()
                : 0;

            return [
                'size' => (int) ($result['ContentLength'] ?? 0),
                'lastModified' => $timestamp,
                'mimeType' => (string) ($result['ContentType'] ?? 'application/octet-stream'),
            ];
        } catch (S3Exception $e) {
            if ($this->isNotFoundException($e)) {
                throw FileNotFoundException::forPath($path);
            }

            throw new FilesystemException(
                message: "Failed to get info for: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify the file exists and your AWS credentials are correct',
                previous: $e,
            );
        }
    }

    /**
     * @throws FileNotFoundException|FilesystemException
     */
    public function read(
        string $path,
    ): string {
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
            ]);

            return (string) $result['Body'];
        } catch (S3Exception $e) {
            if ($this->isNotFoundException($e)) {
                throw FileNotFoundException::forPath($path);
            }

            throw new FilesystemException(
                message: "Failed to read file: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify the file exists and your AWS credentials are correct',
                previous: $e,
            );
        }
    }

    /**
     * @throws FileNotFoundException|FilesystemException
     */
    public function readStream(
        string $path,
    ): mixed {
        try {
            $result = $this->client->getObject([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
            ]);

            $body = $result['Body'];

            if (method_exists($body, 'detach')) {
                return $body->detach();
            }

            return $body;
        } catch (S3Exception $e) {
            if ($this->isNotFoundException($e)) {
                throw FileNotFoundException::forPath($path);
            }

            throw new FilesystemException(
                message: "Failed to read file stream: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify the file exists and your AWS credentials are correct',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function write(
        string $path,
        string $contents,
        array $options = [],
    ): bool {
        try {
            $params = [
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
                'Body' => $contents,
                'ContentType' => $options['content_type'] ?? $this->detectMimeType($path),
            ];

            if (isset($options['visibility'])) {
                $params['ACL'] = $this->visibilityToAcl($options['visibility']);
            }

            $this->client->putObject($params);

            return true;
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to write file: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function writeStream(
        string $path,
        mixed $resource,
        array $options = [],
    ): bool {
        if (!is_resource($resource)) {
            throw new FilesystemException(
                message: 'Invalid stream resource provided',
                context: 'Expected a valid stream resource',
                suggestion: 'Ensure the resource is a valid, open stream',
            );
        }

        try {
            $params = [
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
                'Body' => $resource,
                'ContentType' => $options['content_type'] ?? $this->detectMimeType($path),
            ];

            if (isset($options['visibility'])) {
                $params['ACL'] = $this->visibilityToAcl($options['visibility']);
            }

            $this->client->putObject($params);

            return true;
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to write stream to file: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function append(
        string $path,
        string $contents,
    ): bool {
        try {
            $existing = '';

            try {
                $existing = $this->read($path);
            } catch (FileNotFoundException) {
                // File doesn't exist yet, start fresh
            }

            return $this->write($path, $existing . $contents);
        } catch (FilesystemException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new FilesystemException(
                message: "Failed to append to file: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function delete(
        string $path,
    ): bool {
        try {
            $this->client->deleteObject([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
            ]);

            return true;
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to delete file: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function copy(
        string $source,
        string $destination,
    ): bool {
        try {
            $this->client->copyObject([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($destination),
                'CopySource' => $this->copySource($source),
            ]);

            return true;
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to copy '$source' to '$destination'",
                context: $e->getMessage(),
                suggestion: 'Verify both paths are correct and your AWS credentials have the necessary permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function move(
        string $source,
        string $destination,
    ): bool {
        $this->copy($source, $destination);
        $this->delete($source);

        return true;
    }

    /**
     * @throws FileNotFoundException|FilesystemException
     */
    public function size(
        string $path,
    ): int {
        return $this->head($path)['size'];
    }

    /**
     * @throws FileNotFoundException|FilesystemException
     */
    public function lastModified(
        string $path,
    ): int {
        return $this->head($path)['lastModified'];
    }

    /**
     * @throws FileNotFoundException|FilesystemException
     */
    public function mimeType(
        string $path,
    ): string {
        return $this->head($path)['mimeType'];
    }

    /**
     * @throws FilesystemException
     */
    public function listDirectory(
        string $path = '/',
    ): DirectoryListingInterface {
        try {
            $normalized = rtrim($path, '/');
            $prefix = ($normalized === '' || $normalized === '/')
                ? ($this->config->prefix !== '' ? $this->config->prefix . '/' : '')
                : rtrim($this->prefixPath($normalized), '/') . '/';

            $entries = [];
            $continuationToken = null;

            do {
                $params = [
                    'Bucket' => $this->config->bucket,
                    'Prefix' => $prefix,
                    'Delimiter' => '/',
                ];

                if ($continuationToken !== null) {
                    $params['ContinuationToken'] = $continuationToken;
                }

                $result = $this->client->listObjectsV2($params);

                $contents = $result['Contents'] ?? [];

                foreach ($contents as $object) {
                    $key = $this->stripPrefix((string) $object['Key']);

                    // Skip the directory marker itself
                    if (
                        $key === rtrim($path, '/') . '/'
                        || $key === ''
                    ) {
                        continue;
                    }

                    $lastModified = $object['LastModified'] ?? null;
                    $timestamp = $lastModified instanceof DateTimeInterface
                        ? $lastModified->getTimestamp()
                        : 0;

                    $entries[] = new DirectoryEntry(
                        path: $key,
                        isDirectory: false,
                        size: (int) ($object['Size'] ?? 0),
                        lastModified: $timestamp,
                    );
                }

                $commonPrefixes = $result['CommonPrefixes'] ?? [];

                foreach ($commonPrefixes as $commonPrefix) {
                    $dirPath = rtrim($this->stripPrefix((string) $commonPrefix['Prefix']), '/');

                    if ($dirPath === '') {
                        continue;
                    }

                    $entries[] = new DirectoryEntry(
                        path: $dirPath,
                        isDirectory: true,
                        size: 0,
                        lastModified: 0,
                    );
                }

                $isTruncated = (bool) ($result['IsTruncated'] ?? false);
                $continuationToken = $isTruncated ? ($result['NextContinuationToken'] ?? null) : null;
            } while ($continuationToken !== null);

            return new DirectoryListing($entries);
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to list directory: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify the path is correct and your AWS credentials have the necessary permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function makeDirectory(
        string $path,
    ): bool {
        try {
            $key = rtrim($this->prefixPath($path), '/') . '/';

            $this->client->putObject([
                'Bucket' => $this->config->bucket,
                'Key' => $key,
                'Body' => '',
                'ContentType' => 'application/x-directory',
            ]);

            return true;
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to create directory: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function deleteDirectory(
        string $path,
    ): bool {
        $this->pathNormalizer->normalizeForDeletion($path);

        try {
            $prefix = rtrim($this->prefixPath($path), '/') . '/';
            $continuationToken = null;

            do {
                $params = [
                    'Bucket' => $this->config->bucket,
                    'Prefix' => $prefix,
                ];

                if ($continuationToken !== null) {
                    $params['ContinuationToken'] = $continuationToken;
                }

                $result = $this->client->listObjectsV2($params);
                $objects = $result['Contents'] ?? [];

                if ($objects !== []) {
                    $deleteObjects = array_map(
                        static fn (array $object): array => ['Key' => $object['Key']],
                        $objects,
                    );

                    $deleteResult = $this->client->deleteObjects([
                        'Bucket' => $this->config->bucket,
                        'Delete' => [
                            'Objects' => $deleteObjects,
                        ],
                    ]);

                    $errors = $deleteResult['Errors'] ?? [];

                    if ($errors !== []) {
                        $failedKeys = array_map(
                            static fn (array $error): string => (string) $error['Key'],
                            $errors,
                        );
                        $keyList = implode(', ', $failedKeys);

                        throw new FilesystemException(
                            message: "Failed to delete objects in '$path': $keyList",
                            context: 'deleteObjects reported errors for the listed keys',
                            suggestion: 'Verify your AWS credentials have delete permissions for all objects',
                        );
                    }
                }

                $isTruncated = (bool) ($result['IsTruncated'] ?? false);
                $continuationToken = $isTruncated ? ($result['NextContinuationToken'] ?? null) : null;
            } while ($continuationToken !== null);

            return true;
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to delete directory: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function setVisibility(
        string $path,
        string $visibility,
    ): bool {
        try {
            $this->client->putObjectAcl([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
                'ACL' => $this->visibilityToAcl($visibility),
            ]);

            return true;
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to set visibility on: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * @throws FilesystemException
     */
    public function visibility(
        string $path,
    ): string {
        try {
            $result = $this->client->getObjectAcl([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
            ]);

            $grants = $result['Grants'] ?? [];

            foreach ($grants as $grant) {
                $grantee = $grant['Grantee'] ?? [];
                $permission = $grant['Permission'] ?? '';

                $uri = $grantee['URI'] ?? '';

                if (
                    $uri === 'http://acs.amazonaws.com/groups/global/AllUsers'
                    && $permission === 'READ'
                ) {
                    return 'public';
                }
            }

            return 'private';
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to get visibility of: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * The visibility, or null when the service answers 501 because it has no ACLs.
     *
     * @throws FilesystemException
     */
    private function visibilityOrNull(
        string $path,
    ): ?string {
        try {
            return $this->visibility($path);
        } catch (FilesystemException $e) {
            $previous = $e->getPrevious();

            if (
                $previous instanceof S3Exception
                && $previous->getStatusCode() === 501
            ) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Generate a public URL for the given path.
     */
    public function url(
        string $path,
    ): string {
        $prefixedPath = $this->prefixPath($path);

        if ($this->config->url !== null) {
            return rtrim($this->config->url, '/') . '/' . ltrim($prefixedPath, '/');
        }

        if (
            $this->config->endpoint !== null
            && $this->config->pathStyleEndpoint
        ) {
            return rtrim($this->config->endpoint, '/')
                . '/' . $this->config->bucket
                . '/' . ltrim($prefixedPath, '/');
        }

        return 'https://' . $this->config->bucket
            . '.s3.' . $this->config->region
            . '.amazonaws.com/' . ltrim($prefixedPath, '/');
    }

    /**
     * Generate a temporary (pre-signed) URL for the given path.
     *
     * The expiration must be 1 second to 7 days (the SigV4 limit), a fraction of a second rounds up,
     * and null means one hour.
     *
     * @throws FilesystemException|InvalidDurationException
     */
    public function temporaryUrl(
        string $path,
        ?Duration $expiration = null,
    ): string {
        $expiration ??= Duration::fromSeconds(self::DEFAULT_TEMPORARY_URL_EXPIRATION_SECONDS);

        if (
            $expiration < Duration::fromSeconds(1)
            || $expiration > Duration::fromSeconds(self::MAX_TEMPORARY_URL_EXPIRATION)
        ) {
            throw new FilesystemException(
                message: 'Invalid temporary URL expiration: ' . Durations::describe($expiration),
                context: 'S3 pre-signed URLs must expire between 1 and ' . self::MAX_TEMPORARY_URL_EXPIRATION . ' seconds (7 days)',
                suggestion: 'Pass an expiration of at least 1 second and no more than ' . self::MAX_TEMPORARY_URL_EXPIRATION . ' seconds',
            );
        }

        $command = $this->client->getCommand('GetObject', [
            'Bucket' => $this->config->bucket,
            'Key' => $this->prefixPath($path),
        ]);

        $expiresAt = new DateTimeImmutable('+' . Durations::toSeconds($expiration) . ' seconds');

        /** @var RequestInterface $request */
        $request = $this->client->createPresignedRequest($command, $expiresAt);

        return (string) $request->getUri();
    }

    /**
     * Build the bucket-qualified CopySource, URL-encoding each key segment so
     * characters such as `?`, `#`, `+` and spaces stay part of the key instead
     * of becoming a query string (e.g. `?versionId=`) or breaking the request.
     *
     * @throws PathException
     */
    private function copySource(
        string $source,
    ): string {
        $segments = array_map(rawurlencode(...), explode('/', $this->prefixPath($source)));

        return $this->config->bucket . '/' . implode('/', $segments);
    }

    /**
     * @throws PathException
     */
    private function prefixPath(
        string $path,
    ): string {
        $normalized = $this->pathNormalizer->normalize($path);

        // Keep a trailing slash: on S3 'dir/' is the directory marker object, distinct from 'dir'.
        if (
            $normalized !== ''
            && str_ends_with($path, '/')
        ) {
            $normalized .= '/';
        }

        if ($this->config->prefix === '') {
            return $normalized;
        }

        return $this->config->prefix . '/' . $normalized;
    }

    private function stripPrefix(
        string $key,
    ): string {
        if ($this->config->prefix === '') {
            return $key;
        }

        $prefix = $this->config->prefix . '/';

        if (str_starts_with($key, $prefix)) {
            return substr($key, strlen($prefix));
        }

        return $key;
    }

    private function isNotFoundException(
        S3Exception $e,
    ): bool {
        $code = $e->getAwsErrorCode();

        return $code === 'NoSuchKey'
            || $code === 'NotFound'
            || $code === '404'
            || $e->getStatusCode() === 404;
    }

    private function detectMimeType(
        string $path,
    ): string {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return self::MIME_TYPES[$extension] ?? 'application/octet-stream';
    }

    private function visibilityToAcl(
        string $visibility,
    ): string {
        return $visibility === 'public' ? 'public-read' : 'private';
    }
}
