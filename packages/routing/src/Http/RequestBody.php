<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Closure;
use JsonException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;

/**
 * The raw request body, read on first access rather than when the request is built.
 *
 * A request whose body is never read (a form post, a multipart upload, a GET) never copies
 * it into memory. The limit applies to every method: a body whose declared length is over it
 * is never read, and a stream is read at most one byte past it, so a body larger than the
 * limit (declared or not) throws a 413 instead of exhausting memory_limit.
 */
class RequestBody
{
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
            throw RequestBodyTooLargeException::fromLengths($this->declaredLength, $this->maxLength);
        }
    }

    /**
     * @throws RequestBodyTooLargeException when the declared or the actual length exceeds the limit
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
            throw RequestBodyTooLargeException::fromLengths(strlen($contents), $this->maxLength);
        }

        return $this->contents = $contents;
    }

    /**
     * Parse the body as urlencoded form data, once, on first call (used for the PUT, PATCH and
     * DELETE bodies PHP does not parse into `$_POST`).
     *
     * @return array<string, mixed>
     * @throws RequestBodyTooLargeException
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
     * @throws RequestBodyTooLargeException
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
