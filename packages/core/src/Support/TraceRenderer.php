<?php

declare(strict_types=1);

namespace Marko\Core\Support;

use Throwable;

/**
 * Renders exception traces without call arguments.
 *
 * getTraceAsString() and (string) $throwable print the first bytes of every
 * string argument unless zend.exception_ignore_args is on, and those arguments
 * can hold passwords or tokens that must not reach logs. Use this renderer
 * wherever a trace is written to a log, stream or store.
 */
class TraceRenderer
{
    /**
     * The throwable in (string) $throwable format, without call arguments: each previous
     * exception first (innermost first), joined with "Next" like PHP does.
     */
    public static function describe(
        Throwable $throwable,
    ): string {
        $description = sprintf(
            "%s: %s in %s:%d\nStack trace:\n%s",
            $throwable::class,
            $throwable->getMessage(),
            $throwable->getFile(),
            $throwable->getLine(),
            self::trace($throwable),
        );

        $previous = $throwable->getPrevious();

        if ($previous === null) {
            return $description;
        }

        return self::describe($previous) . "\n\nNext " . $description;
    }

    /**
     * The trace in getTraceAsString() format, without call arguments.
     */
    public static function trace(
        Throwable $throwable,
    ): string {
        $lines = [];

        foreach ($throwable->getTrace() as $index => $frame) {
            $location = isset($frame['file'])
                ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')'
                : '[internal function]';
            $lines[] = sprintf(
                '#%d %s: %s%s%s()',
                $index,
                $location,
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'],
            );
        }

        $lines[] = '#' . count($lines) . ' {main}';

        return implode("\n", $lines);
    }
}
