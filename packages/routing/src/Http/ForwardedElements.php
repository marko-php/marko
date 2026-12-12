<?php

declare(strict_types=1);

namespace Marko\Routing\Http;

use Generator;

/**
 * Reads the elements of a `Forwarded` header (RFC 7239) from the right.
 *
 * The right end is what the trusted proxy wrote. Everything in front of it may come from the
 * visitor and may be broken on purpose, for example with a quote that is never closed. So the
 * header is split from the end to the start, one element at a time, and an element is only read
 * when the caller asks for it: damage to the left of the element the caller stops at never
 * matters.
 */
class ForwardedElements
{
    /**
     * The characters of a parameter name (RFC 7230 token), in lower case.
     */
    private const string TOKEN_CHARACTERS = "!#$%&'*+-.^_`|~0123456789abcdefghijklmnopqrstuvwxyz";

    /**
     * The elements, newest first. An element is the parameters by lower-case name, or null when it
     * is broken (an unclosed quote, a repeated or a malformed parameter) and nothing in it, or in
     * front of it, can be trusted.
     *
     * @return Generator<int, array<string, string>|null>
     */
    public static function fromRight(
        string $header,
    ): Generator {
        $end = strlen($header);
        $inQuote = false;

        for ($position = $end - 1; $position >= 0; $position--) {
            $character = $header[$position];

            if ($character === '"') {
                $backslashes = self::backslashesBefore($header, $position);

                // A quote with an odd number of backslashes in front of it is escaped.
                if ($backslashes % 2 === 0) {
                    $inQuote = !$inQuote;
                }

                // The run is counted once, by the quote behind it, so the work stays linear.
                $position -= $backslashes;
            } elseif (
                $character === ','
                && !$inQuote
            ) {
                yield self::parse(substr($header, $position + 1, $end - $position - 1));

                $end = $position;
            }
        }

        yield $inQuote ? null : self::parse(substr($header, 0, $end));
    }

    /**
     * The length of the run of backslashes that ends right before the position.
     */
    private static function backslashesBefore(
        string $header,
        int $position,
    ): int {
        $count = 0;

        while (
            $position - $count > 0
            && $header[$position - $count - 1] === '\\'
        ) {
            $count++;
        }

        return $count;
    }

    /**
     * @return array<string, string>|null null when the element is broken
     */
    private static function parse(
        string $element,
    ): ?array {
        $parameters = [];

        foreach (self::splitParameters($element) as $parameter) {
            $parameter = trim($parameter, " \t");

            if ($parameter === '') {
                continue;
            }

            $equals = strpos($parameter, '=');

            if (
                $equals === false
                || $equals === 0
            ) {
                return null;
            }

            $name = strtolower(substr($parameter, 0, $equals));
            $value = self::value(substr($parameter, $equals + 1));

            if (
                strspn($name, self::TOKEN_CHARACTERS) !== strlen($name)
                || $value === null
                || array_key_exists($name, $parameters)
            ) {
                return null;
            }

            $parameters[$name] = $value;
        }

        return $parameters;
    }

    /**
     * The value of a parameter: a quoted string without its quotes and escapes, or a token as
     * written. Null when it is malformed: text after the closing quote, a quote that is never
     * closed, or a quote inside a value that is not quoted.
     */
    private static function value(
        string $value,
    ): ?string {
        if (
            $value === ''
            || $value[0] !== '"'
        ) {
            return str_contains($value, '"') ? null : $value;
        }

        $unescaped = '';
        $last = strlen($value) - 1;

        for ($position = 1; $position <= $last; $position++) {
            $character = $value[$position];

            if ($character === '"') {
                return $position === $last ? $unescaped : null;
            }

            if ($character === '\\') {
                $position++;

                if ($position > $last) {
                    return null;
                }

                $character = $value[$position];
            }

            $unescaped .= $character;
        }

        return null;
    }

    /**
     * Split at the semicolons that are outside a quoted value.
     *
     * @return list<string>
     */
    private static function splitParameters(
        string $element,
    ): array {
        $parameters = [];
        $start = 0;
        $inQuote = false;

        for ($position = 0, $length = strlen($element); $position < $length; $position++) {
            $character = $element[$position];

            if ($character === '\\') {
                // The next character is escaped, so it is neither a quote nor a separator.
                $position++;
            } elseif ($character === '"') {
                $inQuote = !$inQuote;
            } elseif (
                $character === ';'
                && !$inQuote
            ) {
                $parameters[] = substr($element, $start, $position - $start);
                $start = $position + 1;
            }
        }

        $parameters[] = substr($element, $start);

        return $parameters;
    }
}
