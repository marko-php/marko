<?php

declare(strict_types=1);

namespace Marko\Pagination;

use JsonException;
use JsonSerializable;
use Marko\Pagination\Contracts\CursorInterface;
use Marko\Pagination\Exceptions\InvalidCursorException;
use Marko\Pagination\Exceptions\PaginationException;

/**
 * @phpstan-consistent-constructor
 */
readonly class Cursor implements CursorInterface, JsonSerializable
{
    /**
     * @param array<string, mixed> $params
     */
    public function __construct(
        private array $params,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function parameters(): array
    {
        return $this->params;
    }

    public function parameter(
        string $name,
    ): mixed {
        return $this->params[$name] ?? null;
    }

    /**
     * @throws JsonException
     */
    public function encode(): string
    {
        return rtrim(
            strtr(base64_encode(json_encode($this->params, JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );
    }

    /**
     * @return string the cursor string that `links.next` holds
     * @throws JsonException
     */
    public function jsonSerialize(): mixed
    {
        return $this->encode();
    }

    /**
     * @throws InvalidCursorException
     */
    public static function decode(
        string $encoded,
    ): static {
        if (
            $encoded === ''
            || preg_match('/\s/', $encoded) === 1
        ) {
            throw PaginationException::invalidCursor($encoded);
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        if ($decoded === false) {
            throw PaginationException::invalidCursor($encoded);
        }

        $data = json_decode($decoded, true);

        if (!is_array($data)) {
            throw PaginationException::invalidCursor($encoded);
        }

        return new static($data);
    }
}
