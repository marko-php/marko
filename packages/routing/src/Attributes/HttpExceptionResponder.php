<?php

declare(strict_types=1);

namespace Marko\Routing\Attributes;

use Attribute;
use Throwable;

/**
 * Registers an HttpExceptionResponderInterface implementation with the
 * ExceptionRenderer.
 *
 * Responders are discovered at boot and asked highest priority first, like
 * #[Observer]. The first one that returns a Response handles the exception.
 *
 * The optional filters decide which exceptions the responder is asked about.
 * Each takes one value or a list, `null` means no filter. Filters combine with
 * AND, entries within one filter with OR:
 * - exception: classes or interfaces, a subclass matches too
 * - method: upper-case HTTP methods, `GET` also covers `HEAD`
 * - path: request paths where `*` matches any characters, e.g. `/api/*`
 */
#[Attribute(Attribute::TARGET_CLASS)]
readonly class HttpExceptionResponder
{
    /**
     * @param class-string<Throwable>|list<class-string<Throwable>>|null $exception
     * @param string|list<string>|null $method
     * @param string|list<string>|null $path
     */
    public function __construct(
        public int $priority = 0,
        public string|array|null $exception = null,
        public string|array|null $method = null,
        public string|array|null $path = null,
    ) {}
}
