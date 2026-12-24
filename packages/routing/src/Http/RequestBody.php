<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Closure;
use JsonException;
use Marko\Core\Support\ErrorCapture;
use Marko\Core\Support\StreamContext;
use Marko\Routing\Exceptions\RequestBodyStreamException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use StreamException;

/**
 * The raw request body, read on first access rather than when the request is built.
 *
 * A request whose body is never read (a form post, a multipart upload, a GET) never copies
 * it into memory. The limit applies to every method: a body whose declared length is over it
 * is never read, and the contents of a stream body are read at most one byte past it, so a body
 * larger than the limit (declared or not) throws a 413 instead of exhausting memory_limit. A copy
 * (copyTo()), or a read of a fromResource() body, reads at most one chunk past the limit and never
 * writes past it.
 */
class RequestBody
{
    private const int CHUNK_SIZE = 65536;

    private ?string $contents = null;

    /**
     * @var array<string, mixed>|null the parsed urlencoded form fields
     */
    private ?array $decodedForm = null;

    /**
     * @var array{0: mixed, 1: ?string}|null the decoded JSON payload and the decoder error, if any
     */
    private ?array $decodedJson = null;

    /**
     * @param Closure(): string $reader reads the whole body; called at most once
     */
    public function __construct(
        private readonly Closure $reader,
        private readonly int $declaredLength = 0,
        private readonly int $maxLength = 0,
        private readonly ?Closure $opener = null,
    ) {}

    public static function fromString(
        string $contents,
    ): self {
        return new self(static fn (): string => $contents, strlen($contents));
    }

    /**
     * A body read from a stream (such as `php://input`) the first time it is accessed. With a
     * limit, the read stops one byte past it, so an oversized body is never copied whole.
     *
     * @param int $declaredLength the length the client declared (`Content-Length`), 0 when unknown
     * @param int $maxLength the largest body that may be read, 0 for no limit
     */
    public static function fromStream(
        string $uri,
        int $declaredLength = 0,
        int $maxLength = 0,
    ): self {
        return new self(
            static fn (): string => (string) file_get_contents(
                $uri,
                length: $maxLength > 0 ? $maxLength + 1 : null,
            ),
            $declaredLength,
            $maxLength,
            static fn (): mixed => self::open($uri),
        );
    }

    /**
     * A body held in an open stream resource (for example a PSR-7 stream), handed out as it is.
     *
     * @param resource $resource
     * @throws RequestBodyStreamException when the body is read after the resource was closed or used up (inside the reader), or when $resource is not a readable stream
     */
    public static function fromResource(
        mixed $resource,
        int $declaredLength = 0,
        int $maxLength = 0,
    ): self {
        if (
            !is_resource($resource)
            || get_resource_type($resource) !== 'stream'
            || strpbrk((string) stream_get_meta_data($resource)['mode'], 'r+') === false
        ) {
            throw RequestBodyStreamException::notAStream($resource);
        }

        $handedOut = false;
        $opener = static function () use ($resource, &$handedOut): mixed {
            if (!is_resource($resource)) {
                throw RequestBodyStreamException::alreadyConsumed();
            }

            if (stream_get_meta_data($resource)['seekable']) {
                if (!rewind($resource)) {
                    throw RequestBodyStreamException::alreadyConsumed();
                }
            } elseif (
                $handedOut
                || (int) ftell($resource) > 0
            ) {
                throw RequestBodyStreamException::alreadyConsumed();
            }

            $handedOut = true;

            return $resource;
        };

        return new self(
            static function () use ($opener, $maxLength): string {
                $source = $opener();
                $contents = '';

                while (!feof($source)) {
                    $contents .= self::readChunk($source);

                    if (
                        $maxLength > 0
                        && strlen($contents) > $maxLength
                    ) {
                        break;
                    }
                }

                return $contents;
            },
            $declaredLength,
            $maxLength,
            $opener,
        );
    }

    /**
     * The body of the current PHP request, for any method. A body larger than `post_max_size`
     * (for a POST, PHP has already discarded `$_POST` and `$_FILES`) is never read: accessing it,
     * or reading the form fields or files, throws {@see RequestBodyTooLargeException}.
     *
     * @param array<string, mixed> $server
     */
    public static function fromGlobals(
        array $server,
    ): self {
        return self::fromStream(
            'php://input',
            max(0, (int) ($server['CONTENT_LENGTH'] ?? 0)),
            self::maxLengthFrom((string) ini_get('post_max_size')),
        );
    }

    /**
     * The body limit for a `post_max_size` value; 0 (no limit) for `0`, an empty value or a negative one.
     */
    public static function maxLengthFrom(
        string $postMaxSize,
    ): int {
        if ($postMaxSize === '') {
            return 0;
        }

        return max(0, ini_parse_quantity($postMaxSize));
    }

    /**
     * Whether the declared length is over the limit, so the body will not be read.
     */
    public function exceedsLimit(): bool
    {
        return $this->maxLength > 0
            && $this->declaredLength > $this->maxLength;
    }

    /**
     * Compares lengths only; never reads the body.
     *
     * @throws RequestBodyTooLargeException when the declared length exceeds the limit
     */
    public function ensureWithinLimit(): void
    {
        if ($this->exceedsLimit()) {
            throw RequestBodyTooLargeException::fromLengths(
                declaredLength: $this->declaredLength,
                maxLength: $this->maxLength,
            );
        }
    }

    /**
     * @throws RequestBodyTooLargeException|RequestBodyStreamException when the declared or the actual length exceeds the limit, or a stream body cannot be read
     */
    public function contents(): string
    {
        if ($this->contents !== null) {
            return $this->contents;
        }

        $this->ensureWithinLimit();

        $contents = ($this->reader)();

        if (
            $this->maxLength > 0
            && strlen($contents) > $this->maxLength
        ) {
            throw RequestBodyTooLargeException::fromLengths(
                declaredLength: strlen($contents),
                maxLength: $this->maxLength,
            );
        }

        return $this->contents = $contents;
    }

    /**
     * Copies the body into an open, writable stream in chunks, without holding it as a string, and returns the
     * bytes written. Never closes the target or the source.
     *
     * @param resource $target
     * @throws RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function copyTo(
        mixed $target,
    ): int {
        $this->assertWritable($target);
        $this->ensureWithinLimit();

        if ($this->readAsString()) {
            return $this->write($target, $this->contents(), 0);
        }

        $source = ($this->opener)();
        $total = 0;

        while (!feof($source)) {
            $chunk = self::readChunk($source);

            if (
                $this->maxLength > 0
                && $total + strlen($chunk) > $this->maxLength
            ) {
                throw RequestBodyTooLargeException::whileCopying(copiedLength: $total, maxLength: $this->maxLength);
            }

            $total += $this->write($target, $chunk, $total);
        }

        return $total;
    }

    /**
     * The body as a readable stream.
     *
     * @return resource
     * @throws RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function stream(): mixed
    {
        $this->ensureWithinLimit();

        if (!$this->readAsString()) {
            return ($this->opener)();
        }

        $stream = fopen('php://temp', 'w+b');
        $this->write($stream, $this->contents(), 0);
        rewind($stream);

        return $stream;
    }

    /**
     * @throws RequestBodyStreamException
     */
    private function assertWritable(
        mixed $target,
    ): void {
        if (
            !is_resource($target)
            || get_resource_type($target) !== 'stream'
        ) {
            throw RequestBodyStreamException::targetNotWritable('it is ' . get_debug_type($target));
        }

        if (strpbrk((string) stream_get_meta_data($target)['mode'], 'waxc+') === false) {
            throw RequestBodyStreamException::targetNotWritable('it was opened read-only');
        }
    }

    /**
     * @return resource
     * @throws RequestBodyStreamException when the stream cannot be opened
     */
    private static function open(
        string $uri,
    ): mixed {
        try {
            $handle = fopen($uri, 'rb', context: StreamContext::throwing());
        } catch (StreamException $e) {
            throw RequestBodyStreamException::unreadable(
                reason: "cannot open $uri: " . StreamContext::reason($e),
                previous: $e,
            );
        }

        if ($handle === false) {
            throw RequestBodyStreamException::unreadable("cannot open $uri: " . StreamContext::lastReason());
        }

        return $handle;
    }

    /**
     * Reads the next chunk. An empty chunk is only the end of the body when the stream says so after the read.
     *
     * @throws RequestBodyStreamException when the read fails or the source returns nothing before its end
     */
    private static function readChunk(
        mixed $source,
    ): string {
        $chunk = ErrorCapture::run($reason, fn (): string|false => fread($source, self::CHUNK_SIZE));

        if ($chunk === false) {
            throw RequestBodyStreamException::unreadable($reason);
        }

        if (
            $chunk === ''
            && !feof($source)
        ) {
            throw RequestBodyStreamException::unreadable('the source returned no data before its end');
        }

        return $chunk;
    }

    /**
     * Writes all of $data, repeating after a short write.
     *
     * @param int $writtenBefore the bytes already written to the target, for the error
     * @throws RequestBodyStreamException when the target stops accepting bytes
     */
    private function write(
        mixed $target,
        string $data,
        int $writtenBefore,
    ): int {
        $offset = 0;
        $length = strlen($data);

        while ($offset < $length) {
            try {
                $written = ErrorCapture::run(
                    $reason,
                    fn (): int|false => fwrite($target, substr($data, $offset)),
                );
            } catch (StreamException $e) {
                throw RequestBodyStreamException::writeFailed(
                    writtenLength: $writtenBefore + $offset,
                    reason: StreamContext::reason($e),
                    previous: $e,
                );
            }

            if (
                $written === false
                || $written === 0
            ) {
                throw RequestBodyStreamException::writeFailed(
                    writtenLength: $writtenBefore + $offset,
                    reason: $reason,
                );
            }

            $offset += $written;
        }

        return $length;
    }

    private function readAsString(): bool
    {
        return $this->contents !== null
            || $this->opener === null;
    }

    /**
     * Parse the body as urlencoded form data, once, on first call (used for the PUT, PATCH and
     * DELETE bodies PHP does not parse into `$_POST`).
     *
     * @return array<string, mixed>
     * @throws RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function decodeForm(): array
    {
        if ($this->decodedForm !== null) {
            return $this->decodedForm;
        }

        parse_str($this->contents(), $form);

        return $this->decodedForm = $form;
    }

    /**
     * Decode the body as JSON, once. An empty body decodes to an empty payload.
     *
     * @return array{0: mixed, 1: ?string} the decoded payload and the decoder error, if any
     * @throws RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function decodeJson(): array
    {
        if ($this->decodedJson !== null) {
            return $this->decodedJson;
        }

        $contents = $this->contents();

        if (trim($contents) === '') {
            return $this->decodedJson = [[], null];
        }

        try {
            return $this->decodedJson = [json_decode($contents, true, flags: JSON_THROW_ON_ERROR), null];
        } catch (JsonException $e) {
            return $this->decodedJson = [[], $e->getMessage()];
        }
    }
}
