<?php

declare(strict_types=1);

use Marko\Core\Support\TraceRenderer;

const TRACE_RENDERER_SECRET = 'repro-secret-value-1234';

function traceRendererThrowWith(
    string $secret,
): never {
    throw new RuntimeException('inner failure');
}

function traceRendererThrowOuter(
    string $secret,
    Throwable $previous,
): never {
    throw new LogicException('outer failure', 0, $previous);
}

/**
 * Builds an exception whose raw trace holds call arguments, whatever php.ini says.
 */
function traceRendererCapture(
    ?Throwable $previous = null,
): Throwable {
    $original = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        try {
            if ($previous === null) {
                traceRendererThrowWith(TRACE_RENDERER_SECRET);
            }

            traceRendererThrowOuter(TRACE_RENDERER_SECRET, $previous);
        } catch (Throwable $throwable) {
            return $throwable;
        }
    } finally {
        ini_set('zend.exception_ignore_args', (string) $original);
    }
}

describe('TraceRenderer', function (): void {
    it('renders each frame as file, line and call without arguments', function (): void {
        $exception = traceRendererCapture();

        expect(array_merge(...array_column($exception->getTrace(), 'args')))->toContain(TRACE_RENDERER_SECRET);

        $trace = TraceRenderer::trace($exception);

        expect($trace)->not->toContain(substr(TRACE_RENDERER_SECRET, 0, 15))
            ->and($trace)->toContain(
                __FILE__ . '(' . $exception->getTrace()[0]['line'] . '): traceRendererThrowWith()',
            )
            ->and($trace)->toStartWith('#0 ');
    });

    it('ends the trace with the main line', function (): void {
        $exception = traceRendererCapture();
        $lines = explode("\n", TraceRenderer::trace($exception));

        expect(end($lines))->toBe('#' . (count($lines) - 1) . ' {main}')
            ->and(count($lines))->toBe(count($exception->getTrace()) + 1);
    });

    it(
        'describes a throwable with class, message, location, stack trace and previous chain without arguments',
        function (): void {
            $inner = traceRendererCapture();
            $outer = traceRendererCapture($inner);

            expect(array_merge(...array_column($outer->getTrace(), 'args')))->toContain(TRACE_RENDERER_SECRET);

            $description = TraceRenderer::describe($outer);

            expect($description)->not->toContain(substr(TRACE_RENDERER_SECRET, 0, 15))
                ->and($description)->toStartWith(
                    'RuntimeException: inner failure in ' . $inner->getFile() . ':' . $inner->getLine()
                    . "\nStack trace:\n" . TraceRenderer::trace($inner)
                    . "\n\nNext LogicException: outer failure in " . $outer->getFile() . ':' . $outer->getLine()
                    . "\nStack trace:\n" . TraceRenderer::trace($outer),
                );
        },
    );
});
