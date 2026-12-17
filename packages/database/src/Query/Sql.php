<?php

declare(strict_types=1);

namespace Marko\Database\Query;

/**
 * An explicit SQL expression used as a value in update(), such as `attempts + 1`.
 *
 * Security: the expression is checked like whereRaw(): no semicolons, comment
 * markers or backticks. Never interpolate user-supplied values into it; pass
 * them as positional `?` bindings.
 */
readonly class Sql
{
    /**
     * @param array<int, mixed> $bindings Positional bindings for the ? placeholders
     */
    public function __construct(
        public string $sql,
        public array $bindings = [],
    ) {}

    /**
     * @param array<int, mixed> $bindings Positional bindings for the ? placeholders
     */
    public static function expr(
        string $expression,
        array $bindings = [],
    ): self {
        return new self($expression, $bindings);
    }
}
