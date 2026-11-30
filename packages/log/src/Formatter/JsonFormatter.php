<?php

declare(strict_types=1);

namespace Marko\Log\Formatter;

use DateTimeInterface;
use JsonException;
use Marko\Log\Contracts\LogFormatterInterface;
use Marko\Log\LogRecord;
use stdClass;

/**
 * Writes each record as one JSON object per line, for log collectors (Docker, Kubernetes, CloudWatch,
 * Loki, ...). Context is normalized first, so a value that JSON cannot encode is replaced, never fatal.
 */
readonly class JsonFormatter implements LogFormatterInterface
{
    public const string MAX_DEPTH_REACHED = ContextNormalizer::MAX_DEPTH_REACHED;

    public const int DEFAULT_MAX_DEPTH = ContextNormalizer::DEFAULT_MAX_DEPTH;

    /**
     * JSON escapes newlines, C0 controls and U+2028/U+2029 itself, so one record is always one line.
     */
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_THROW_ON_ERROR;

    private ContextRedactor $redactor;

    private ContextNormalizer $normalizer;

    /**
     * @param list<string> $redactKeys Context keys (case-insensitive, at any depth) whose values are replaced with [redacted]
     * @param int $maxDepth Nesting depth after which context values are replaced with [max depth reached]
     */
    public function __construct(
        array $redactKeys = ContextRedactor::DEFAULT_KEYS,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
    ) {
        $this->redactor = new ContextRedactor($redactKeys);
        $this->normalizer = new ContextNormalizer($maxDepth);
    }

    /**
     * @throws JsonException
     */
    public function format(
        LogRecord $record,
    ): string {
        // Normalizing first bounds the depth, so redaction never walks a recursive array.
        $record = $this->redactor->redact($this->normalizer->normalizeRecord($record));

        $json = json_encode([
            'datetime' => $record->datetime->format(DateTimeInterface::RFC3339_EXTENDED),
            'level' => $record->level->value,
            'channel' => $record->channel,
            'message' => $record->interpolatedMessage(),
            'context' => $record->context === [] ? new stdClass() : $record->context,
        ], self::JSON_FLAGS);

        return $json . "\n";
    }
}
