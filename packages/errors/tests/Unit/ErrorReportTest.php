<?php

declare(strict_types=1);

namespace Marko\Errors\Tests\Unit;

use DateTimeImmutable;
use Exception;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\UnencodableValueException;
use Marko\Core\Support\JsonEncoder;
use Marko\Errors\ErrorReport;
use Marko\Errors\RequestContext;
use Marko\Errors\Severity;
use ReflectionClass;

describe('ErrorReport', function (): void {
    it('creates report from throwable with message and code', function (): void {
        $exception = new Exception('Test error message', 42);

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->message)->toBe('Test error message');
        expect($report->code)->toBe(42);
    });

    it('captures the throwable instance', function (): void {
        $exception = new Exception('Test error');

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->throwable)->toBe($exception);
    });

    it('captures the stack trace as array', function (): void {
        $exception = new Exception('Test error');

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->trace)->toBeArray();
        expect($report->trace)->toBe($exception->getTrace());
    });

    it('captures the file and line where error occurred', function (): void {
        $exception = new Exception('Test error');

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->file)->toBe($exception->getFile());
        expect($report->line)->toBe($exception->getLine());
    });

    it('captures the severity level', function (): void {
        $exception = new Exception('Test error');

        $report = ErrorReport::fromThrowable($exception, Severity::Warning, new DateTimeImmutable());

        expect($report->severity)->toBe(Severity::Warning);
    });

    it('uses the given timestamp for the report', function (): void {
        $timestamp = new DateTimeImmutable('2026-01-01 12:00:00 UTC');

        $report = ErrorReport::fromThrowable(new Exception('Test error'), Severity::Error, $timestamp);

        expect($report->timestamp)->toBe($timestamp);
    });

    it('extracts context from MarkoException', function (): void {
        $exception = new MarkoException(
            message: 'Test error',
            context: 'This happened during module loading',
        );

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->context)->toBe('This happened during module loading');
    });

    it('extracts suggestion from MarkoException', function (): void {
        $exception = new MarkoException(
            message: 'Test error',
            suggestion: 'Try restarting the server',
        );

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->suggestion)->toBe('Try restarting the server');
    });

    it('carries the context and suggestion of an UnencodableValueException in the error report', function (): void {
        try {
            JsonEncoder::encode(['callback' => fn (): int => 1]);
        } catch (UnencodableValueException $exception) {
        }

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->context)
            ->toBe($exception->getContext())
            ->not->toBe('')
            ->and($report->suggestion)
            ->toBe($exception->getSuggestion())
            ->not->toBe('');
    });

    it('returns empty context for non-MarkoException', function (): void {
        $exception = new Exception('Test error');

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->context)->toBe('');
    });

    it('returns empty suggestion for non-MarkoException', function (): void {
        $exception = new Exception('Test error');

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->suggestion)->toBe('');
    });

    it('captures previous exception when present', function (): void {
        $previous = new Exception('Previous error');
        $exception = new Exception('Test error', 0, $previous);

        $report = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report->previous)->toBe($previous);
    });

    it('provides unique identifier for the error report', function (): void {
        $exception = new Exception('Test error');

        $report1 = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());
        $report2 = ErrorReport::fromThrowable($exception, Severity::Error, new DateTimeImmutable());

        expect($report1->id)->toBeString();
        expect($report1->id)->not->toBeEmpty();
        expect($report1->id)->not->toBe($report2->id);
    });

    it('carries the request context it was created with', function (): void {
        $request = new RequestContext(method: 'POST', path: '/orders', route: 'OrderController::store');

        $report = ErrorReport::fromThrowable(
            new Exception('Test error'),
            Severity::Error,
            new DateTimeImmutable(),
            $request,
        );

        expect($report->request)->toBe($request)
            ->and($request->method)->toBe('POST')
            ->and($request->path)->toBe('/orders')
            ->and($request->route)->toBe('OrderController::store');
    });

    it('has no request context by default', function (): void {
        $report = ErrorReport::fromThrowable(new Exception('Test error'), Severity::Error, new DateTimeImmutable());

        expect($report->request)->toBeNull();
    });

    it('is immutable after creation', function (): void {
        $reflection = new ReflectionClass(ErrorReport::class);

        expect($reflection->isReadOnly())->toBeTrue();
    });
});
