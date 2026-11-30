<?php

declare(strict_types=1);

namespace Marko\Session\Handler;

/**
 * Converts a session payload stored in PHP's legacy `php` serialize format
 * (`key|<serialized value>` repeated) to the `php_serialize` format
 * (one serialized array).
 *
 * The conversion is purely textual: a scanner over the serialize grammar finds
 * where each value ends, and the value bytes are copied untouched, so nothing
 * is ever unserialized and no object is instantiated. session_decode() cannot
 * do this: it needs an active session, and it instantiates objects.
 *
 * A payload that is already php_serialize, or empty, comes back unchanged. So
 * does a payload that cannot be parsed, or that holds an `r:`/`R:` reference
 * (their indexes span the whole legacy payload and shift inside the new outer
 * array), so PHP rejects it loudly instead of the session silently resetting.
 */
class LegacyPayloadConverter
{
    private const string PHP_SERIALIZE_PREFIX = '/\Aa:\d+:\{/';

    private const string SCALAR = '/\G(?:N;|b:[01];|i:-?\d+;|d:(?:NAN|-?INF|-?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?);)/';

    private const int MAX_DEPTH = 256;

    public function convert(
        string $payload,
    ): string {
        if (
            $payload === ''
            || preg_match(self::PHP_SERIALIZE_PREFIX, $payload) === 1
        ) {
            return $payload;
        }

        $entries = [];
        $length = strlen($payload);
        $offset = 0;

        while ($offset < $length) {
            $pipe = strpos($payload, '|', $offset);

            if ($pipe === false) {
                return $payload;
            }

            $end = $this->valueEnd($payload, $pipe + 1, 0);

            if ($end === null) {
                return $payload;
            }

            $key = substr($payload, $offset, $pipe - $offset);
            $entries[] = 's:' . strlen($key) . ':"' . $key . '";' . substr($payload, $pipe + 1, $end - $pipe - 1);
            $offset = $end;
        }

        return 'a:' . count($entries) . ':{' . implode('', $entries) . '}';
    }

    /**
     * Offset just past the serialized value starting at $offset, or null when
     * the bytes there are not a value this scanner accepts.
     */
    private function valueEnd(
        string $payload,
        int $offset,
        int $depth,
    ): ?int {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }

        return match ($payload[$offset] ?? '') {
            'N', 'b', 'i', 'd' => $this->scalarEnd($payload, $offset),
            's' => $this->stringEnd($payload, $offset),
            'a' => $this->arrayEnd($payload, $offset, $depth),
            'O' => $this->objectEnd($payload, $offset, $depth),
            'E' => $this->enumEnd($payload, $offset),
            'C' => $this->customObjectEnd($payload, $offset),
            default => null,
        };
    }

    private function scalarEnd(
        string $payload,
        int $offset,
    ): ?int {
        if (preg_match(self::SCALAR, $payload, $match, 0, $offset) !== 1) {
            return null;
        }

        return $offset + strlen($match[0]);
    }

    private function stringEnd(
        string $payload,
        int $offset,
    ): ?int {
        return $this->quotedEnd($payload, $offset, 's', ';');
    }

    private function enumEnd(
        string $payload,
        int $offset,
    ): ?int {
        return $this->quotedEnd($payload, $offset, 'E', ';');
    }

    /**
     * End of `<tag>:<len>:"<len bytes>"<terminator>`.
     */
    private function quotedEnd(
        string $payload,
        int $offset,
        string $tag,
        string $terminator,
    ): ?int {
        $end = $this->afterQuoted($payload, $offset, $tag);

        if ($end === null) {
            return null;
        }

        return substr($payload, $end, 2) === '"' . $terminator
            ? $end + 2
            : null;
    }

    /**
     * Offset of the closing quote of `<tag>:<len>:"<len bytes>`.
     */
    private function afterQuoted(
        string $payload,
        int $offset,
        string $tag,
    ): ?int {
        if (preg_match('/\G' . $tag . ':(\d+):"/', $payload, $match, 0, $offset) !== 1) {
            return null;
        }

        $end = $offset + strlen($match[0]) + (int) $match[1];

        return $end < strlen($payload)
            ? $end
            : null;
    }

    private function arrayEnd(
        string $payload,
        int $offset,
        int $depth,
    ): ?int {
        if (preg_match('/\Ga:(\d+):\{/', $payload, $match, 0, $offset) !== 1) {
            return null;
        }

        return $this->membersEnd($payload, $offset + strlen($match[0]), (int) $match[1], $depth);
    }

    private function objectEnd(
        string $payload,
        int $offset,
        int $depth,
    ): ?int {
        $end = $this->afterQuoted($payload, $offset, 'O');

        if (
            $end === null
            || preg_match('/\G":(\d+):\{/', $payload, $match, 0, $end) !== 1
        ) {
            return null;
        }

        return $this->membersEnd($payload, $end + strlen($match[0]), (int) $match[1], $depth);
    }

    private function customObjectEnd(
        string $payload,
        int $offset,
    ): ?int {
        $end = $this->afterQuoted($payload, $offset, 'C');

        if (
            $end === null
            || preg_match('/\G":(\d+):\{/', $payload, $match, 0, $end) !== 1
        ) {
            return null;
        }

        $dataEnd = $end + strlen($match[0]) + (int) $match[1];

        return substr($payload, $dataEnd, 1) === '}'
            ? $dataEnd + 1
            : null;
    }

    /**
     * End of $count key/value pairs followed by the closing brace.
     */
    private function membersEnd(
        string $payload,
        int $offset,
        int $count,
        int $depth,
    ): ?int {
        for ($member = 0; $member < $count * 2; $member++) {
            $offset = $this->valueEnd($payload, $offset, $depth + 1);

            if ($offset === null) {
                return null;
            }
        }

        return ($payload[$offset] ?? '') === '}'
            ? $offset + 1
            : null;
    }
}
