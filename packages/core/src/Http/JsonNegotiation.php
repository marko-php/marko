<?php

declare(strict_types=1);

namespace Marko\Core\Http;

class JsonNegotiation
{
    /**
     * Whether a response to these two request headers should be JSON.
     *
     * When Accept names HTML or JSON, the one with the higher q wins and JSON wins a tie; q=0
     * refuses a type, and a wildcard never beats a named type. When Accept is missing or empty,
     * or names neither but accepts any type, a JSON Content-Type means JSON. Anything else is
     * not JSON. A malformed header never throws.
     */
    public static function wantsJson(
        ?string $accept,
        ?string $contentType,
    ): bool {
        $ranges = self::ranges($accept ?? '');

        if ($ranges === []) {
            return self::isJson($contentType);
        }

        $jsonQuality = self::highestQuality($ranges, fn (string $type): bool => self::isJsonType($type));
        $htmlQuality = self::highestQuality($ranges, fn (string $type): bool => self::isHtmlType($type)) ?? 0.0;

        if ($jsonQuality !== null) {
            return $jsonQuality > 0
                && $jsonQuality >= $htmlQuality;
        }

        if ($htmlQuality > 0) {
            return false;
        }

        $allowsAnything = array_any(
            $ranges,
            fn (array $range): bool => $range['type'] === '*/*'
                && $range['q'] > 0,
        );

        return $allowsAnything
            && self::isJson($contentType);
    }

    /**
     * The same, read from server variables, for code that runs outside the router.
     *
     * @param array<array-key, mixed> $server
     */
    public static function serverWantsJson(
        array $server,
    ): bool {
        return self::wantsJson(
            self::stringValue($server, 'HTTP_ACCEPT'),
            self::stringValue($server, 'HTTP_CONTENT_TYPE') ?? self::stringValue($server, 'CONTENT_TYPE'),
        );
    }

    /** Whether a Content-Type is application/json or ends in +json. */
    public static function isJson(
        ?string $contentType,
    ): bool {
        return self::isJsonType(strtolower(trim(explode(';', $contentType ?? '')[0])));
    }

    /**
     * @param array<array-key, mixed> $server
     */
    private static function stringValue(
        array $server,
        string $key,
    ): ?string {
        $value = $server[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    private static function isJsonType(
        string $mediaType,
    ): bool {
        return $mediaType === 'application/json'
            || str_ends_with($mediaType, '+json');
    }

    private static function isHtmlType(
        string $mediaType,
    ): bool {
        return $mediaType === 'text/html'
            || $mediaType === 'application/xhtml+xml';
    }

    /**
     * The highest q among the ranges that name a format, or null when none does.
     *
     * @param list<array{type: string, q: float}> $ranges
     * @param callable(string): bool $namesFormat
     */
    private static function highestQuality(
        array $ranges,
        callable $namesFormat,
    ): ?float {
        $qualities = array_column(
            array_filter(
                $ranges,
                fn (array $range): bool => $namesFormat($range['type']),
            ),
            'q',
        );

        return $qualities === [] ? null : max($qualities);
    }

    /**
     * @return list<array{type: string, q: float}>
     */
    private static function ranges(
        string $accept,
    ): array {
        $ranges = [];

        foreach (explode(',', $accept) as $range) {
            $parts = explode(';', $range);
            $type = strtolower(trim($parts[0]));

            if ($type === '') {
                continue;
            }

            $ranges[] = ['type' => $type, 'q' => self::quality(array_slice($parts, 1))];
        }

        return $ranges;
    }

    /**
     * @param list<string> $parameters
     */
    private static function quality(
        array $parameters,
    ): float {
        foreach ($parameters as $parameter) {
            [$name, $value] = array_pad(explode('=', $parameter, 2), 2, '');

            if (strtolower(trim($name)) === 'q') {
                $value = trim($value);

                return is_numeric($value) ? min(1.0, max(0.0, (float) $value)) : 1.0;
            }
        }

        return 1.0;
    }
}
