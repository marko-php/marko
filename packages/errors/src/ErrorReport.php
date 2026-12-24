<?php

declare(strict_types=1);

namespace Marko\Errors;

use DateTimeImmutable;
use Marko\Core\Exceptions\DetailedExceptionInterface;
use Throwable;

readonly class ErrorReport
{
    /**
     * @param list<array<string, mixed>> $trace
     */
    private function __construct(
        public string $id,
        public string $message,
        public int|string $code,
        public Throwable $throwable,
        public array $trace,
        public string $file,
        public int $line,
        public Severity $severity,
        public DateTimeImmutable $timestamp,
        public string $context,
        public string $suggestion,
        public ?Throwable $previous,
        public ?RequestContext $request,
    ) {}

    public static function fromThrowable(
        Throwable $throwable,
        Severity $severity,
        DateTimeImmutable $timestamp,
        ?RequestContext $request = null,
    ): self {
        return new self(
            bin2hex(random_bytes(16)),
            $throwable->getMessage(),
            $throwable->getCode(),
            $throwable,
            $throwable->getTrace(),
            $throwable->getFile(),
            $throwable->getLine(),
            $severity,
            $timestamp,
            $throwable instanceof DetailedExceptionInterface ? $throwable->getContext() : '',
            $throwable instanceof DetailedExceptionInterface ? $throwable->getSuggestion() : '',
            $throwable->getPrevious(),
            $request,
        );
    }
}
