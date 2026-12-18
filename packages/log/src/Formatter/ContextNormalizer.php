<?php

declare(strict_types=1);

namespace Marko\Log\Formatter;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Support\HiddenProperties;
use Marko\Log\LogRecord;
use stdClass;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Turns log context into plain arrays and scalars, so redaction and encoding see every value a
 * formatter will write. Shared by every formatter.
 */
readonly class ContextNormalizer
{
    public const string MAX_DEPTH_REACHED = '[max depth reached]';

    public const string CIRCULAR_REFERENCE = '[circular reference]';

    public const int DEFAULT_MAX_DEPTH = 10;

    /**
     * @param int $maxDepth Nesting depth after which context values are replaced with [max depth reached]
     */
    public function __construct(
        private int $maxDepth = self::DEFAULT_MAX_DEPTH,
    ) {}

    public function normalizeRecord(
        LogRecord $record,
    ): LogRecord {
        $context = [];

        foreach ($record->context as $key => $value) {
            $context[$key] = $this->normalize($value, 2);
        }

        return new LogRecord(
            level: $record->level,
            message: $record->message,
            context: $context,
            datetime: $record->datetime,
            channel: $record->channel,
        );
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<int, true> $ancestors Ids of the objects being walked, to cut cycles
     * @return array<array-key, mixed>|string
     */
    private function normalizeArray(
        array $values,
        int $depth,
        array $ancestors,
    ): array|string {
        if ($depth > $this->maxDepth) {
            return self::MAX_DEPTH_REACHED;
        }

        $normalized = [];

        foreach ($values as $key => $value) {
            $normalized[$key] = $this->normalize($value, $depth + 1, $ancestors);
        }

        return $normalized;
    }

    /**
     * @param array<int, true> $ancestors Ids of the objects being walked, to cut cycles
     */
    private function normalize(
        mixed $value,
        int $depth,
        array $ancestors = [],
    ): mixed {
        return match (true) {
            is_array($value) => $this->normalizeArray($value, $depth, $ancestors),
            is_float($value)
                && is_nan($value) => 'NAN',
            is_float($value)
                && is_infinite($value) => $value > 0 ? 'INF' : '-INF',
            $value instanceof Throwable => $this->normalizeThrowable($value, $depth),
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof JsonSerializable => $this->normalizeJsonSerializable($value, $depth, $ancestors),
            $value instanceof Stringable => (string) $value,
            is_object($value) => $this->normalizeObject($value, $depth, $ancestors),
            is_resource($value), get_debug_type($value) === 'resource (closed)' => get_debug_type($value),
            default => $value,
        };
    }

    /**
     * What json_encode would write, normalized like any other value so it is redacted too. An object
     * whose jsonSerialize() throws is written as its class name.
     *
     * @param array<int, true> $ancestors Ids of the objects being walked, to cut cycles
     */
    private function normalizeJsonSerializable(
        JsonSerializable $object,
        int $depth,
        array $ancestors,
    ): mixed {
        $id = spl_object_id($object);

        if (isset($ancestors[$id])) {
            return self::CIRCULAR_REFERENCE;
        }

        try {
            $serialized = $object->jsonSerialize();
        } catch (Throwable) {
            // A log entry must never be lost to a value that cannot describe itself.
            return $object::class;
        }

        if ($serialized === $object) {
            return $object instanceof Stringable
                ? (string) $object
                : $this->normalizeObject($object, $depth, $ancestors);
        }

        if (
            $serialized instanceof stdClass
            && get_object_vars($serialized) === []
        ) {
            return $object::class;
        }

        return $this->normalize($serialized, $depth, $ancestors + [$id => true]);
    }

    /**
     * Public properties only, so the output matches what any caller could read. An object without
     * any is written as its class name.
     *
     * @param array<int, true> $ancestors Ids of the objects being walked, to cut cycles
     * @return array<string, mixed>|string
     */
    private function normalizeObject(
        object $object,
        int $depth,
        array $ancestors,
    ): array|string {
        $id = spl_object_id($object);

        if (isset($ancestors[$id])) {
            return self::CIRCULAR_REFERENCE;
        }

        try {
            $properties = get_object_vars(HiddenProperties::omit($object));
        } catch (HiddenPropertyException) {
            // A log entry must never be lost to a misplaced #[Hidden].
            return $object::class;
        }

        if ($properties === []) {
            return $object::class;
        }

        return $this->normalizeArray($properties, $depth, $ancestors + [$id => true]);
    }

    /**
     * The trace follows php.ini: call arguments appear only when zend.exception_ignore_args is off, and
     * PHP masks every #[SensitiveParameter] argument either way.
     *
     * @return array<string, mixed>|string
     */
    private function normalizeThrowable(
        Throwable $throwable,
        int $depth,
    ): array|string {
        if ($depth > $this->maxDepth) {
            return self::MAX_DEPTH_REACHED;
        }

        $normalized = [
            'class' => $throwable::class,
            'message' => $throwable->getMessage(),
            'code' => $throwable->getCode(),
            'file' => $throwable->getFile(),
            'line' => $throwable->getLine(),
            'trace' => $throwable->getTraceAsString(),
        ];

        $previous = $throwable->getPrevious();

        if ($previous !== null) {
            $normalized['previous'] = $this->normalizeThrowable($previous, $depth + 1);
        }

        return $normalized;
    }
}
