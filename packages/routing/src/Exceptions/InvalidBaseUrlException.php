<?php

declare(strict_types=1);

namespace Marko\Routing\Exceptions;

class InvalidBaseUrlException extends UrlGenerationException
{
    public static function forUrl(
        string $url,
    ): self {
        return new self(
            message: "routing.url is not a valid base URL: '$url'",
            context: 'routing.url comes from the APP_URL environment variable unless config/routing.php sets it, and absolute and signed URLs are built on it',
            suggestion: 'Start it with http:// or https:// and a host, without a query or fragment, e.g. APP_URL=https://example.com',
        );
    }
}
