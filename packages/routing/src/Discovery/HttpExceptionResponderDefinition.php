<?php

declare(strict_types=1);

namespace Marko\Routing\Discovery;

use Marko\Core\Exceptions\HttpExceptionInterface;
use Marko\Routing\Http\HttpExceptionResponderInterface;
use Marko\Routing\Http\Request;
use Marko\Routing\PathPattern;
use Throwable;

/**
 * A discovered #[HttpExceptionResponder] class, its priority and its filters.
 *
 * An empty filter list means no filter.
 */
readonly class HttpExceptionResponderDefinition
{
    /**
     * @param class-string<HttpExceptionResponderInterface> $className
     * @param list<class-string<Throwable>> $exceptions
     * @param list<string> $methods Upper-case HTTP methods
     * @param list<string> $paths Patterns where `*` matches any characters
     */
    public function __construct(
        public string $className,
        public int $priority,
        public array $exceptions = [],
        public array $methods = [],
        public array $paths = [],
    ) {}

    /**
     * Whether this responder wants to see the exception on this request.
     */
    public function matches(
        HttpExceptionInterface $exception,
        Request $request,
    ): bool {
        return $this->matchesException($exception)
            && $this->matchesMethod($request)
            && $this->matchesPath($request);
    }

    private function matchesPath(
        Request $request,
    ): bool {
        $path = $request->path();

        return $this->paths === []
            || array_any($this->paths, fn (string $pattern): bool => PathPattern::matches($pattern, $path));
    }

    private function matchesException(
        HttpExceptionInterface $exception,
    ): bool {
        return $this->exceptions === []
            || array_any($this->exceptions, fn (string $class): bool => $exception instanceof $class);
    }

    private function matchesMethod(
        Request $request,
    ): bool {
        $method = $request->method();

        return $this->methods === []
            || in_array($method, $this->methods, true)
            // A GET route also answers HEAD, so a GET filter covers it too.
            || (
                $method === 'HEAD'
                && in_array('GET', $this->methods, true)
            );
    }
}
