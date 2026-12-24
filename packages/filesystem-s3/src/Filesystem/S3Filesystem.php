<?php

declare(strict_types=1);

namespace Marko\Filesystem\S3\Filesystem;

use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use DateTimeInterface;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Time\Durations;
use Marko\Filesystem\Contracts\DirectoryListingInterface;
use Marko\Filesystem\Contracts\DirectUploadInterface;
use Marko\Filesystem\Contracts\FilesystemInterface;
use Marko\Filesystem\Contracts\RangedReadInterface;
use Marko\Filesystem\Contracts\TemporaryUrlInterface;
use Marko\Filesystem\Exceptions\FileNotFoundException;
use Marko\Filesystem\Exceptions\FileRangeException;
use Marko\Filesystem\Exceptions\FilesystemException;
use Marko\Filesystem\Exceptions\PathException;
use Marko\Filesystem\Exceptions\UploadException;
use Marko\Filesystem\Exceptions\UploadNotFoundException;
use Marko\Filesystem\Exceptions\UploadStoredException;
use Marko\Filesystem\Path\BackslashPolicy;
use Marko\Filesystem\Path\PathNormalizer;
use Marko\Filesystem\S3\Config\S3Config;
use Marko\Filesystem\Stream\RangeReader;
use Marko\Filesystem\Values\DirectoryEntry;
use Marko\Filesystem\Values\DirectoryListing;
use Marko\Filesystem\Values\FileInfo;
use Marko\Filesystem\Values\UploadSession;
use Psr\Http\Message\RequestInterface;
use Throwable;
use Time\Duration;

readonly class S3Filesystem implements DirectUploadInterface, FilesystemInterface, RangedReadInterface, TemporaryUrlInterface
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

    /**
     * Smallest part S3 accepts in a multipart upload of more than one part (5 MiB).
     */
    private const int MIN_PART_SIZE = 5242880;

    /**
     * Largest part S3 accepts (5 GiB).
     */
    private const int MAX_PART_SIZE = 5368709120;

    /**
     * Most parts S3 accepts in one multipart upload.
     */
    private const int MAX_PART_COUNT = 10000;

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
     * Read a byte range with an HTTP Range request and stream the answer.
     *
     * The request runs at the call, only reading the chunks is lazy. With the SDK's
     * default handler and allow_url_fopen on, the answer is streamed from the
     * connection. Without allow_url_fopen Guzzle falls back to cURL, which ignores
     * the stream option: the bytes are the same, but the range is buffered in
     * php://temp first.
     *
     * @return iterable<string>
     * @throws FileNotFoundException|FileRangeException|FilesystemException
     */
    public function readRange(
        string $path,
        int $offset,
        ?int $length = null,
    ): iterable {
        if (
            $offset < 0
            || (
                $length !== null
                && $length < 1
            )
        ) {
            throw FileRangeException::invalid($path, $offset, $length);
        }

        // A last byte beyond PHP_INT_MAX would turn into a float: ask for the rest of the file instead.
        $requestedLast = ($length === null || $length > PHP_INT_MAX - $offset)
            ? null
            : $offset + $length - 1;
        $end = (string) $requestedLast;

        try {
            $result = $this->client->getObject([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
                'Range' => "bytes=$offset-$end",
                '@http' => ['stream' => true],
            ]);
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 416) {
                throw FileRangeException::outsideFile($path, $offset, null);
            }

            if ($this->isNotFoundException($e)) {
                throw FileNotFoundException::forPath($path);
            }

            throw new FilesystemException(
                message: "Failed to read byte range of file: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify the file exists and your AWS credentials are correct',
                previous: $e,
            );
        }

        $expectedLength = $this->honouredRangeLength($result, $path, $offset, $requestedLast);

        $stream = $result['Body']->detach();

        if ($stream === null) {
            throw new FilesystemException(
                message: "S3 answered the byte range of '$path' without a stream",
                context: "Requested offset $offset" . ($requestedLast === null ? ' to the end of the file' : ", last byte $requestedLast"),
                suggestion: 'Check that the endpoint answers ranged reads with a body; the response may be exhausted or already read',
            );
        }

        return RangeReader::read(
            $stream,
            $expectedLength,
            $path,
        );
    }

    /**
     * The number of bytes the answer to a ranged request holds, from its ContentRange.
     *
     * A service that ignores the Range answers with the whole file or another part,
     * which would be handed out as the wrong bytes.
     *
     * @param Result<string, mixed> $result
     * @throws FilesystemException
     */
    private function honouredRangeLength(
        Result $result,
        string $path,
        int $offset,
        ?int $requestedLast,
    ): int {
        $contentRange = (string) ($result['ContentRange'] ?? '');

        if (preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', $contentRange, $matches) === 1) {
            $first = (int) $matches[1];
            $last = (int) $matches[2];
            $lastOfFile = (int) $matches[3] - 1;
            $expectedLast = $requestedLast === null
                ? $lastOfFile
                : min($requestedLast, $lastOfFile);

            if (
                $first === $offset
                && $last === $expectedLast
            ) {
                return $last - $first + 1;
            }
        }

        throw new FilesystemException(
            message: "S3 did not honour the byte range requested for '$path': got ContentRange '$contentRange'",
            context: "Requested offset $offset" . ($requestedLast === null ? ' to the end of the file' : ", last byte $requestedLast"),
            suggestion: 'Check that the endpoint supports HTTP Range requests; a service that ignores them would hand out the wrong bytes',
        );
    }

    /**
     * @param array{visibility?: string, content_type?: string} $options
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
     * @param array{visibility?: string, content_type?: string} $options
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
        return $this->presignedUrl(
            'GetObject',
            [
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
            ],
            $expiration ?? Duration::fromSeconds(self::DEFAULT_TEMPORARY_URL_EXPIRATION_SECONDS),
        );
    }

    /**
     * Build a pre-signed URL the client sends part $partNumber of the upload to with PUT.
     *
     * The URL is signed for the host only: S3 cannot enforce the length of the part
     * through it, so completeUpload() compares the parts S3 holds with the session.
     * The expiration follows the same rule as temporaryUrl().
     *
     * @throws FilesystemException|InvalidDurationException|UploadException
     */
    public function partUrl(
        UploadSession $session,
        int $partNumber,
        Duration $expiration,
    ): string {
        // The session refuses a part number outside 1 to partCount().
        $session->partLength($partNumber);

        return $this->presignedUrl(
            'UploadPart',
            [
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($session->path),
                'UploadId' => $session->id,
                'PartNumber' => $partNumber,
            ],
            $expiration,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws FilesystemException|InvalidDurationException
     */
    private function presignedUrl(
        string $commandName,
        array $arguments,
        Duration $expiration,
    ): string {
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

        $command = $this->client->getCommand($commandName, $arguments);

        // Relative, so the SDK counts it from its own signing time and the lifetime is exact.
        $expires = '+' . Durations::toSeconds($expiration) . ' seconds';

        /** @var RequestInterface $request */
        $request = $this->client->createPresignedRequest($command, $expires);

        return (string) $request->getUri();
    }

    /**
     * @throws PathException|UploadException|FilesystemException
     */
    public function beginUpload(
        string $path,
        int $size,
        int $partSize,
    ): UploadSession {
        if ($this->pathNormalizer->normalize($path) === '') {
            throw PathException::invalidPath($path, 'An upload needs the path of a file, not the disk root');
        }

        if (str_ends_with($path, '/')) {
            throw PathException::invalidPath(
                $path,
                'An upload needs the path of a file, not a directory: remove the trailing slash',
            );
        }

        $layout = new UploadSession(
            path: $path,
            id: '',
            size: $size,
            partSize: $partSize,
        );

        if ($partSize > self::MAX_PART_SIZE) {
            throw new UploadException(
                message: "S3 does not accept a part size of $partSize bytes",
                context: "Upload of '$path': size $size bytes, part size $partSize bytes",
                suggestion: 'Use a part size of at most ' . self::MAX_PART_SIZE . ' bytes (5 GiB)',
            );
        }

        if ($layout->partCount() > self::MAX_PART_COUNT) {
            throw new UploadException(
                message: "S3 does not accept an upload of {$layout->partCount()} parts, the limit is " . self::MAX_PART_COUNT,
                context: "Upload of '$path': size $size bytes, part size $partSize bytes",
                suggestion: 'Use a part size of at least ' . (intdiv(
                    $size - 1,
                    self::MAX_PART_COUNT,
                ) + 1) . ' bytes for this size',
            );
        }

        if (
            $layout->partCount() > 1
            && $partSize < self::MIN_PART_SIZE
        ) {
            throw new UploadException(
                message: "S3 does not accept a part size of $partSize bytes for an upload of {$layout->partCount()} parts",
                context: "Upload of '$path': size $size bytes, part size $partSize bytes",
                suggestion: 'Use a part size of at least ' . self::MIN_PART_SIZE . ' bytes (5 MiB), or a part size of at least the size for a single part',
            );
        }

        try {
            $result = $this->client->createMultipartUpload([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($path),
                'ContentType' => $this->detectMimeType($path),
            ]);
        } catch (S3Exception $e) {
            throw new FilesystemException(
                message: "Failed to begin an upload to: '$path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }

        $uploadId = (string) ($result['UploadId'] ?? '');

        if ($uploadId === '') {
            throw new FilesystemException(
                message: "S3 began the upload to '$path' without an upload id",
                context: "Upload of '$path': size $size bytes, part size $partSize bytes",
                suggestion: 'Try again; if it keeps happening, check the S3 endpoint is S3-compatible and supports multipart uploads',
            );
        }

        return new UploadSession(
            path: $path,
            id: $uploadId,
            size: $size,
            partSize: $partSize,
        );
    }

    /**
     * Join the parts S3 holds into the file.
     *
     * The URL of a part cannot enforce its length (the SDK never signs Content-Length),
     * so the parts S3 lists are the check.
     *
     * @throws FilesystemException|UploadException|UploadNotFoundException|UploadStoredException
     */
    public function completeUpload(
        UploadSession $session,
    ): FileInfo {
        $key = $this->prefixPath($session->path);

        try {
            $parts = $this->listedParts($session, $key);

            $this->assertPartsMatch($session, $parts);

            $this->client->completeMultipartUpload([
                'Bucket' => $this->config->bucket,
                'Key' => $key,
                'UploadId' => $session->id,
                'MultipartUpload' => [
                    'Parts' => array_map(
                        static fn (int $number, array $part): array => ['PartNumber' => $number, 'ETag' => $part['etag']],
                        array_keys($parts),
                        $parts,
                    ),
                ],
            ]);
        } catch (S3Exception $e) {
            if ($this->isUnknownUpload($e)) {
                throw UploadNotFoundException::forId($session->id);
            }

            throw new FilesystemException(
                message: "Failed to complete the upload of: '$session->path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }

        try {
            $head = $this->head($session->path);
        } catch (FilesystemException $e) {
            throw UploadStoredException::infoUnavailable($session, $e);
        }

        return new FileInfo(
            path: $session->path,
            size: $head['size'],
            lastModified: $head['lastModified'],
            mimeType: $head['mimeType'],
            isDirectory: false,
            visibility: null,
        );
    }

    /**
     * @throws FilesystemException
     */
    public function abortUpload(
        UploadSession $session,
    ): void {
        try {
            $this->client->abortMultipartUpload([
                'Bucket' => $this->config->bucket,
                'Key' => $this->prefixPath($session->path),
                'UploadId' => $session->id,
            ]);
        } catch (S3Exception $e) {
            if ($this->isUnknownUpload($e)) {
                return;
            }

            throw new FilesystemException(
                message: "Failed to abort the upload of: '$session->path'",
                context: $e->getMessage(),
                suggestion: 'Verify your AWS credentials and bucket permissions',
                previous: $e,
            );
        }
    }

    /**
     * @param array<int, array{size: int, etag: string}> $parts
     * @throws UploadException
     */
    private function assertPartsMatch(
        UploadSession $session,
        array $parts,
    ): void {
        $missing = array_values(array_filter(
            range(1, $session->partCount()),
            static fn (int $number): bool => !isset($parts[$number]),
        ));

        if ($missing !== []) {
            throw UploadException::partsMissing($session, $missing);
        }

        $extra = array_filter(
            array_keys($parts),
            static fn (int $number): bool => $number > $session->partCount(),
        );

        if ($extra !== []) {
            throw UploadException::invalidPartNumber(min($extra), $session->partCount());
        }

        foreach ($parts as $number => $part) {
            if ($part['size'] !== $session->partLength($number)) {
                throw UploadException::partSizeMismatch(
                    $session,
                    $number,
                    $session->partLength($number),
                    $part['size'],
                );
            }
        }
    }

    /**
     * Every part S3 holds for the upload, by part number, page by page.
     *
     * @return array<int, array{size: int, etag: string}>
     * @throws FilesystemException|S3Exception
     */
    private function listedParts(
        UploadSession $session,
        string $key,
    ): array {
        $parts = [];
        $marker = null;

        do {
            $arguments = [
                'Bucket' => $this->config->bucket,
                'Key' => $key,
                'UploadId' => $session->id,
            ];

            if ($marker !== null) {
                $arguments['PartNumberMarker'] = $marker;
            }

            $result = $this->client->listParts($arguments);

            foreach ($result['Parts'] ?? [] as $part) {
                $parts[(int) $part['PartNumber']] = [
                    'size' => (int) $part['Size'],
                    'etag' => (string) $part['ETag'],
                ];
            }

            if (!(bool) ($result['IsTruncated'] ?? false)) {
                break;
            }

            $nextMarker = (int) ($result['NextPartNumberMarker'] ?? 0);

            if ($nextMarker <= ($marker ?? 0)) {
                throw new FilesystemException(
                    message: "S3 listed the parts of upload '$session->id' without moving on",
                    context: "A truncated listing of '$session->path' returned the part number marker $nextMarker after " . ($marker ?? 0),
                    suggestion: 'Check that the endpoint pages ListParts correctly; the upload was not completed',
                );
            }

            $marker = $nextMarker;
        } while (true);

        ksort($parts);

        return $parts;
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

    /**
     * Matches the error code, not the status: a missing bucket answers 404 too and must stay loud.
     */
    private function isUnknownUpload(
        S3Exception $e,
    ): bool {
        return $e->getAwsErrorCode() === 'NoSuchUpload';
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
