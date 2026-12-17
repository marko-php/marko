<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Marko\Core\Http\JsonNegotiation;
use Marko\Routing\Exceptions\MalformedJsonException;
use Marko\Routing\Exceptions\RequestBodyStreamException;
use Marko\Routing\Exceptions\RequestBodyTooLargeException;
use Marko\Routing\Exceptions\UploadedFileException;
use NoDiscard;

readonly class Request
{
    /**
     * The raw body, read on first access ({@see body()}, {@see json()}), never when the request is built.
     */
    private RequestBody $body;

    /**
     * What a trusted proxy says about the visitor, set once by the router ({@see withForwardedOrigin()}).
     */
    private ?ForwardedOrigin $forwardedOrigin;

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $cookies
     * @param string|RequestBody $body the raw body, or a RequestBody that reads it on first access
     * @param array<string, UploadedFile|array<mixed>> $files uploaded files, keyed like the form fields that sent them
     */
    public function __construct(
        private array $server = [],
        private array $query = [],
        private array $post = [],
        string|RequestBody $body = '',
        private ?string $controller = null,
        private ?string $action = null,
        private array $cookies = [],
        private array $files = [],
    ) {
        $this->body = $body instanceof RequestBody ? $body : RequestBody::fromString($body);
        $this->forwardedOrigin = null;
    }

    public static function fromGlobals(): self
    {
        // The body is read on first access, so an upload (or any body the app never reads) is not copied into memory
        return new self(
            server: $_SERVER,
            query: $_GET,
            post: $_POST,
            body: RequestBody::fromGlobals($_SERVER),
            cookies: $_COOKIE,
            files: self::normalizeFiles($_FILES),
        );
    }

    public function method(): string
    {
        return strtoupper($this->server['REQUEST_METHOD'] ?? 'GET');
    }

    public function path(): string
    {
        $uri = $this->server['REQUEST_URI'] ?? '/';
        $position = strpos($uri, '?');

        return $position === false ? $uri : substr($uri, 0, $position);
    }

    /**
     * @return ($key is null ? array<string, mixed> : mixed)
     */
    public function query(
        ?string $key = null,
        mixed $default = null,
    ): mixed {
        if ($key === null) {
            return $this->query;
        }

        return $this->query[$key] ?? $default;
    }

    /**
     * Form fields: PHP's `$_POST`, or for a urlencoded PUT, PATCH or DELETE (which PHP does not
     * parse) the body, read and parsed on first access.
     *
     * @return ($key is null ? array<string, mixed> : mixed)
     * @throws RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function post(
        ?string $key = null,
        mixed $default = null,
    ): mixed {
        $post = $this->formFields();

        if ($key === null) {
            return $post;
        }

        return $post[$key] ?? $default;
    }

    /**
     * @return ($key is null ? array<string, string> : mixed)
     */
    public function cookie(
        ?string $key = null,
        mixed $default = null,
    ): mixed {
        if ($key === null) {
            return $this->cookies;
        }

        return $this->cookies[$key] ?? $default;
    }

    /**
     * The raw request body, read on first access.
     *
     * @throws RequestBodyTooLargeException|RequestBodyStreamException when the declared or read body is over the limit (post_max_size)
     */
    public function body(): string
    {
        return $this->body->contents();
    }

    /**
     * Copies the raw request body into an open, writable stream in chunks, without holding it as a string,
     * and returns the bytes written. The limit (post_max_size) holds while copying; when it is passed the
     * target holds an incomplete copy, which the caller deletes. Compare the count with `Content-Length`
     * to detect an upload that was cut off. Neither the target nor the body stream is closed.
     *
     * @param resource $target
     * @throws RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function copyBodyTo(
        mixed $target,
    ): int {
        return $this->body->copyTo($target);
    }

    /**
     * The raw request body as a readable stream. Only the declared length (`Content-Length`) is checked on
     * this path; a body without one is bounded by the server's own limits only. For a body built on a
     * resource (RoadRunner) every call returns the same handle: a later bodyStream(), copyBodyTo() or
     * first body() rewinds it, and closing it makes those throw.
     *
     * @return resource
     * @throws RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function bodyStream(): mixed
    {
        return $this->body->stream();
    }

    /**
     * Read a single uploaded file by field name; nested fields use dot-notation (`user.avatar`).
     *
     * @throws UploadedFileException|RequestBodyTooLargeException when the field holds several files (use files() instead),
     *     or the declared body is over the limit (post_max_size)
     */
    public function file(
        string $key,
    ): ?UploadedFile {
        $this->body->ensureWithinLimit();

        $file = self::dataGet($this->files, $key);

        if (is_array($file)) {
            throw UploadedFileException::multipleFilesForKey($key);
        }

        return $file instanceof UploadedFile ? $file : null;
    }

    /**
     * With no key, every uploaded file keyed like the form fields that sent them.
     * With a key, the files for that field as a list — a single file is wrapped in one.
     *
     * @return array<mixed>
     * @throws RequestBodyTooLargeException
     */
    public function files(
        ?string $key = null,
    ): array {
        $this->body->ensureWithinLimit();

        if ($key === null) {
            return $this->files;
        }

        $files = self::dataGet($this->files, $key);

        if ($files instanceof UploadedFile) {
            return [$files];
        }

        return is_array($files) ? $files : [];
    }

    /**
     * Whether at least one file was uploaded for the field. Check isValid() on the file
     * before using it: an upload that failed (e.g. too large) is still present.
     *
     * @throws RequestBodyTooLargeException
     */
    public function hasFile(
        string $key,
    ): bool {
        return $this->files($key) !== [];
    }

    /**
     * Whether the request body is JSON: a Content-Type of `application/json` or a `+json` structured suffix.
     */
    public function isJson(): bool
    {
        return JsonNegotiation::isJson($this->header('Content-Type'));
    }

    /**
     * Whether the response should be JSON: the higher `q` of HTML and JSON in the Accept header
     * wins and JSON wins a tie. With no preference (Accept is missing, empty or accepts any type), a
     * JSON request body ({@see isJson()}) means JSON. See {@see JsonNegotiation::wantsJson()}.
     */
    public function wantsJson(): bool
    {
        return JsonNegotiation::wantsJson($this->header('Accept'), $this->header('Content-Type'));
    }

    /**
     * Read the decoded JSON body, or a value from it by dot-notation key (`user.email`).
     *
     * Only JSON requests ({@see isJson()}) are decoded; other requests return an empty
     * payload. The body is read and decoded on first access, once. A malformed JSON body
     * throws when it is read, never silently.
     *
     * @throws MalformedJsonException|RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function json(
        ?string $key = null,
        mixed $default = null,
    ): mixed {
        [$json, $jsonError] = $this->isJson() ? $this->body->decodeJson() : [[], null];

        if ($jsonError !== null) {
            throw MalformedJsonException::fromBody(strlen($this->body->contents()), $jsonError);
        }

        if ($key === null) {
            return $json;
        }

        return self::dataGet($json, $key, $default);
    }

    /**
     * Read request input: the JSON body for JSON requests, form data otherwise, then the query string.
     *
     * With no key, returns the query string merged with the body (body values win).
     *
     * @return ($key is null ? array<string, mixed> : mixed)
     * @throws MalformedJsonException|RequestBodyTooLargeException|RequestBodyStreamException
     */
    public function input(
        ?string $key = null,
        mixed $default = null,
    ): mixed {
        $bodyInput = $this->bodyInput();

        if ($key === null) {
            return array_replace($this->query, $bodyInput);
        }

        return self::dataGet($bodyInput, $key)
            ?? self::dataGet($this->query, $key, $default);
    }

    /**
     * A raw server variable, exactly as the web server gave it, whatever a proxy says.
     */
    public function server(
        string $key,
    ): ?string {
        $value = $this->server[$key] ?? null;

        return $value !== null ? (string) $value : null;
    }

    /**
     * The visitor's address: the one a trusted proxy reports, else the peer that connected.
     * The peer itself is always `server('REMOTE_ADDR')`.
     */
    public function ip(): ?string
    {
        return $this->forwardedOrigin?->ip ?? $this->server('REMOTE_ADDR');
    }

    /**
     * The scheme the visitor used: the one a trusted proxy reports, else the server's own
     * (`HTTPS`, then `REQUEST_SCHEME`). A reported `http` wins over `HTTPS=on`, because it is
     * what the visitor used.
     */
    public function scheme(): string
    {
        if ($this->forwardedOrigin?->scheme !== null) {
            return $this->forwardedOrigin->scheme;
        }

        $https = $this->server('HTTPS');

        if (
            $https !== null
            && $https !== ''
            && strtolower($https) !== 'off'
        ) {
            return 'https';
        }

        return strtolower($this->server('REQUEST_SCHEME') ?? '') === 'https' ? 'https' : 'http';
    }

    public function isSecure(): bool
    {
        return $this->scheme() === 'https';
    }

    /**
     * The host the visitor asked for, with its port, as sent: the one a trusted proxy reports,
     * else `HTTP_HOST`, else `SERVER_NAME`. Only a missing `HTTP_HOST` falls back, not an empty one.
     */
    public function host(): ?string
    {
        return $this->forwardedOrigin?->host
            ?? $this->server('HTTP_HOST')
            ?? $this->server('SERVER_NAME');
    }

    #[NoDiscard]
    public function withForwardedOrigin(
        ForwardedOrigin $origin,
    ): self {
        return clone($this, [
            'forwardedOrigin' => $origin,
        ]);
    }

    #[NoDiscard]
    public function withRoute(
        string $controller,
        string $action,
    ): self {
        return clone($this, [
            'controller' => $controller,
            'action' => $action,
        ]);
    }

    public function controller(): ?string
    {
        return $this->controller;
    }

    public function action(): ?string
    {
        return $this->action;
    }

    /**
     * A raw request header, exactly as sent, whatever a proxy says.
     */
    public function header(
        string $name,
        ?string $default = null,
    ): ?string {
        $normalized = strtoupper(str_replace('-', '_', $name));
        $serverKey = 'HTTP_' . $normalized;

        if (isset($this->server[$serverKey])) {
            return (string) $this->server[$serverKey];
        }

        if (
            (
                $normalized === 'CONTENT_TYPE'
                || $normalized === 'CONTENT_LENGTH'
            )
            && isset($this->server[$normalized])
        ) {
            return (string) $this->server[$normalized];
        }

        return $default;
    }

    /**
     * Every raw request header, exactly as sent, whatever a proxy says.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        $headers = [];

        foreach ($this->server as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headerName = str_replace('_', '-', substr($key, 5));
                $headerName = ucwords(strtolower($headerName), '-');
                $headers[$headerName] = $value;
            }
        }

        return $headers;
    }

    /**
     * Convert PHP's $_FILES layout, including the inverted `name[]` / `name[key]` shape PHP
     * produces for multi-file and nested inputs, into a tree of UploadedFile objects keyed like
     * the form fields. Inputs submitted without a file (UPLOAD_ERR_NO_FILE) are left out.
     *
     * @param array<string, mixed> $files
     * @return array<string, UploadedFile|array<mixed>>
     */
    private static function normalizeFiles(
        array $files,
    ): array {
        $normalized = [];

        foreach ($files as $field => $spec) {
            if (
                !is_array($spec)
                || !isset($spec['name'], $spec['tmp_name'], $spec['error'])
            ) {
                continue;
            }

            $file = self::normalizeFileSpec(
                $spec['name'],
                $spec['type'] ?? '',
                $spec['tmp_name'],
                $spec['error'],
                $spec['size'] ?? 0,
            );

            if ($file !== null) {
                $normalized[$field] = $file;
            }
        }

        return $normalized;
    }

    /**
     * @return UploadedFile|array<mixed>|null
     */
    private static function normalizeFileSpec(
        mixed $name,
        mixed $type,
        mixed $tmpName,
        mixed $error,
        mixed $size,
    ): UploadedFile|array|null {
        if (!is_array($name)) {
            if ((int) $error === UPLOAD_ERR_NO_FILE) {
                return null;
            }

            return new UploadedFile(
                tempPath: (string) $tmpName,
                clientFilename: (string) $name,
                clientMediaType: (string) $type,
                size: (int) $size,
                error: (int) $error,
            );
        }

        $children = [];

        foreach ($name as $key => $childName) {
            $child = self::normalizeFileSpec(
                $childName,
                is_array($type) ? ($type[$key] ?? '') : '',
                is_array($tmpName) ? ($tmpName[$key] ?? '') : '',
                is_array($error) ? ($error[$key] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE,
                is_array($size) ? ($size[$key] ?? 0) : 0,
            );

            if ($child !== null) {
                $children[$key] = $child;
            }
        }

        if ($children === []) {
            return null;
        }

        // Re-index list inputs (`photos[]`) so a skipped empty slot leaves no gap
        return array_is_list($name) ? array_values($children) : $children;
    }

    /**
     * @return array<mixed>
     * @throws MalformedJsonException|RequestBodyTooLargeException|RequestBodyStreamException
     */
    private function bodyInput(): array
    {
        if (!$this->isJson()) {
            return $this->formFields();
        }

        $json = $this->json();

        return is_array($json) ? $json : [];
    }

    /**
     * @return array<string, mixed>
     * @throws RequestBodyTooLargeException|RequestBodyStreamException
     */
    private function formFields(): array
    {
        $this->body->ensureWithinLimit();

        if (
            $this->post === []
            && in_array($this->method(), ['PUT', 'PATCH', 'DELETE'], true)
            && $this->mediaType($this->header('Content-Type', '')) === 'application/x-www-form-urlencoded'
        ) {
            return $this->body->decodeForm();
        }

        return $this->post;
    }

    private function mediaType(
        string $headerValue,
    ): string {
        return strtolower(trim(explode(';', $headerValue, 2)[0]));
    }

    /**
     * Read a value by key, walking nested arrays for dot-notation keys when no literal key matches.
     */
    private static function dataGet(
        mixed $data,
        string $key,
        mixed $default = null,
    ): mixed {
        if (!is_array($data)) {
            return $default;
        }

        if (array_key_exists($key, $data)) {
            return $data[$key] ?? $default;
        }

        foreach (explode('.', $key) as $segment) {
            if (
                !is_array($data)
                || !array_key_exists($segment, $data)
            ) {
                return $default;
            }

            $data = $data[$segment];
        }

        return $data ?? $default;
    }
}
