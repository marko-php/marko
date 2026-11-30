<?php

declare(strict_types=1);

namespace Marko\Http\Exceptions;

/**
 * Thrown when a response body is larger than the 'max_response_bytes' request option.
 * The transfer is aborted, so no response is attached; the status code is kept when known.
 */
class ResponseTooLargeException extends HttpException
{
    public function __construct(
        string $message,
        public readonly int $maxBytes,
        public readonly ?int $statusCode = null,
    ) {
        parent::__construct($message);
    }

    /**
     * The message deliberately omits the request URL: it can end up in stored logs.
     */
    public static function exceeded(
        int $maxBytes,
        ?int $statusCode,
        ?int $contentLength = null,
    ): self {
        $status = $statusCode === null ? '' : " (status code $statusCode)";
        $declared = $contentLength === null ? '' : " The response declared a Content-Length of $contentLength bytes.";

        return new self(
            message: "The response$status is larger than the maximum of $maxBytes bytes.$declared"
                . " Raise the 'max_response_bytes' option if the response is legitimate.",
            maxBytes: $maxBytes,
            statusCode: $statusCode,
        );
    }
}
