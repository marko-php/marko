<?php

declare(strict_types=1);

namespace Marko\Errors;

/**
 * The request that was running when an error happened.
 *
 * The path has no query string, and there are no headers or body: they can
 * hold tokens, signatures and passwords that must not reach a reporter.
 */
readonly class RequestContext
{
    public function __construct(
        public string $method,
        public string $path,
        public ?string $route = null,
    ) {}
}
