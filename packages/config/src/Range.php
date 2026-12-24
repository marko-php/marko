<?php

declare(strict_types=1);

namespace Marko\Config;

use Marko\Config\Exceptions\ConfigException;

/**
 * The accepted range of a numeric value: a lower bound, an upper bound, or both.
 */
readonly class Range
{
    private function __construct(
        public int|float|null $min,
        public int|float|null $max,
    ) {}

    /**
     * @throws ConfigException When the minimum is greater than the maximum
     */
    public static function between(
        int|float $min,
        int|float $max,
    ): self {
        if ($min > $max) {
            throw new ConfigException(
                message: sprintf('Range minimum %s is greater than its maximum %s', $min, $max),
                context: 'While building a range with Range::between()',
                suggestion: 'Pass the lower bound first and the upper bound second.',
            );
        }

        return new self($min, $max);
    }

    public static function atLeast(
        int|float $min,
    ): self {
        return new self($min, null);
    }

    public static function atMost(
        int|float $max,
    ): self {
        return new self(null, $max);
    }

    public function contains(
        int|float $value,
    ): bool {
        $belowMin = $this->min !== null
            && $value < $this->min;
        $aboveMax = $this->max !== null
            && $value > $this->max;

        return !$belowMin
            && !$aboveMax;
    }
}
