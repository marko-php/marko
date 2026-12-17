<?php

declare(strict_types=1);

namespace Marko\Pagination\Exceptions;

use Marko\Core\Exceptions\HttpExceptionInterface;

/**
 * A cursor string sent by a client could not be decoded.
 *
 * Rendered by the routing pipeline as 400 Bad Request with a generic message:
 * the received string and how decoding failed stay in the exception (for
 * logs) and are never sent to the client.
 */
class InvalidCursorException extends PaginationException implements HttpExceptionInterface
{
    public function getStatusCode(): int
    {
        return 400;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getResponseData(): array
    {
        return ['message' => 'Invalid cursor.'];
    }
}
