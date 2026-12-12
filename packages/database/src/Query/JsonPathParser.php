<?php

declare(strict_types=1);

namespace Marko\Database\Query;

use Marko\Database\Exceptions\InvalidJsonPathException;

/**
 * Parses and validates JSON path expressions used in query builder calls.
 *
 * Supports two operators:
 *   - "->"  returns a JSON-typed value (preserves type)
 *   - "->>" returns a text value (MySQL wraps with JSON_UNQUOTE; PostgreSQL uses ->>)
 *
 * The operators can be mixed in one path ("data->user->>name"). The last operator decides the
 * result type; an earlier "->>" means the same as "->".
 *
 * Each segment between operators is validated as a plain SQL identifier via IdentifierValidator.
 */
class JsonPathParser
{
    private const string OPERATOR_PATTERN = '/(?<!->)->>?/u';

    /**
     * Determine whether the given string contains a JSON path operator.
     */
    public static function isJsonPath(
        string $expression,
    ): bool {
        return str_contains($expression, '->');
    }

    /**
     * Parse a JSON path expression into a JsonPathExpression value object.
     *
     * @throws InvalidJsonPathException When the path contains injection patterns or invalid segments
     */
    public static function parse(
        string $expression,
    ): JsonPathExpression {
        self::rejectDangerousPatterns($expression);

        if (preg_match_all(self::OPERATOR_PATTERN, $expression, $matches) === false) {
            throw InvalidJsonPathException::invalidPath($expression);
        }

        $operators = $matches[0];
        $operator = array_last($operators) ?? '->';

        // A path with one kind of operator drops empty parts (data->user-> reads as data->user).
        // A path that mixes them keeps them, so an empty segment fails validation.
        $mixesOperators = in_array('->', $operators, true)
            && in_array('->>', $operators, true);
        $parts = preg_split(self::OPERATOR_PATTERN, $expression, -1, $mixesOperators ? 0 : PREG_SPLIT_NO_EMPTY);

        if (
            $parts === false
            || count($parts) < 2
        ) {
            throw InvalidJsonPathException::invalidPath($expression);
        }

        $column = trim($parts[0]);
        $segments = array_map('trim', array_slice($parts, 1));

        self::validateIdentifier($column, $expression);

        foreach ($segments as $segment) {
            self::validateIdentifier($segment, $expression);
        }

        return new JsonPathExpression(
            column: $column,
            segments: $segments,
            operator: $operator,
        );
    }

    /**
     * @throws InvalidJsonPathException When the expression contains SQL injection patterns
     */
    private static function rejectDangerousPatterns(
        string $expression,
    ): void {
        if (
            str_contains($expression, ';')
            || str_contains($expression, '--')
            || str_contains($expression, '/*')
            || str_contains($expression, '*/')
        ) {
            throw InvalidJsonPathException::invalidPath($expression);
        }
    }

    /**
     * @throws InvalidJsonPathException When the identifier fails the whitelist
     */
    private static function validateIdentifier(
        string $identifier,
        string $fullPath,
    ): void {
        if (!IdentifierValidator::isValidIdentifier($identifier)) {
            throw InvalidJsonPathException::invalidSegment($identifier, $fullPath);
        }
    }
}
