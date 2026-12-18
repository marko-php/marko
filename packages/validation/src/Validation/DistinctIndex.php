<?php

declare(strict_types=1);

namespace Marko\Validation\Validation;

/**
 * Counts the values a wildcard key reaches in the data once, so the `distinct` rule can check each
 * element with a lookup instead of walking every sibling. The index is rebuilt only when it is
 * asked about a different key or different data.
 *
 * Two values are the same by the rules `Distinct` documents: with `strict`, identical (`===`);
 * otherwise numeric values by value, other scalars by their string form, and anything else
 * identical. With `ignoreCase`, strings are lowercased first.
 */
class DistinctIndex
{
    private ?string $key = null;

    /** @var array<array-key, mixed>|null */
    private ?array $data = null;

    /** @var array<string, mixed> Every non-null value the key reaches, by concrete path */
    private array $values = [];

    /** @var array<string, int> Values compared with `===`, by fingerprint */
    private array $identical = [];

    /** @var array<string, int> Numeric values, by numeric value */
    private array $numbers = [];

    /** @var array<string, int> Numeric values, by string form */
    private array $numberTexts = [];

    /** @var array<string, int> Non-numeric scalars, by string form */
    private array $texts = [];

    public function __construct(
        private readonly bool $strict,
        private readonly bool $ignoreCase,
    ) {}

    /**
     * Whether another value reached by the key is the same as $value.
     *
     * @param array<array-key, mixed> $data
     */
    public function hasDuplicate(
        string $key,
        array $data,
        string $field,
        mixed $value,
    ): bool {
        if (
            $this->key !== $key
            || $this->data !== $data
        ) {
            $this->build($key, $data);
        }

        $value = $this->fold($value);
        $own = $this->values[$field] ?? null;
        $matches = $this->matches($value);

        if (
            $own !== null
            && $this->same($value, $own)
        ) {
            $matches--;
        }

        return $matches > 0;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function build(
        string $key,
        array $data,
    ): void {
        $this->key = $key;
        $this->data = $data;
        $this->values = [];
        $this->identical = [];
        $this->numbers = [];
        $this->numberTexts = [];
        $this->texts = [];

        $this->collect(explode('.', $key), $data, '');

        foreach ($this->values as $value) {
            $this->register($value);
        }
    }

    /**
     * @param list<string> $segments
     */
    private function collect(
        array $segments,
        mixed $value,
        string $prefix,
    ): void {
        if ($segments === []) {
            if ($value !== null) {
                $this->values[$prefix] = $this->fold($value);
            }

            return;
        }

        if (!is_array($value)) {
            return;
        }

        $segment = array_shift($segments);
        $keys = $segment === '*' ? array_keys($value) : [$segment];

        foreach ($keys as $index) {
            $index = (string) $index;

            if (array_key_exists($index, $value)) {
                $this->collect($segments, $value[$index], $prefix === '' ? $index : "$prefix.$index");
            }
        }
    }

    private function register(
        mixed $value,
    ): void {
        if (
            !$this->strict
            && is_numeric($value)
        ) {
            $this->increment($this->numbers, $this->numberKey($value));
            $this->increment($this->numberTexts, (string) $value);
        } elseif (
            !$this->strict
            && is_scalar($value)
        ) {
            $this->increment($this->texts, (string) $value);
        } else {
            $this->increment($this->identical, $this->fingerprint($value));
        }
    }

    /**
     * @param array<string, int> $counts
     */
    private function increment(
        array &$counts,
        string $key,
    ): void {
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }

    /**
     * How many registered values are the same as $value, $value's own entry included.
     */
    private function matches(
        mixed $value,
    ): int {
        if ($this->strict) {
            return $this->identical[$this->fingerprint($value)] ?? 0;
        }

        if (is_numeric($value)) {
            return ($this->numbers[$this->numberKey($value)] ?? 0)
                + ($this->texts[(string) $value] ?? 0);
        }

        if (is_scalar($value)) {
            return ($this->numberTexts[(string) $value] ?? 0)
                + ($this->texts[(string) $value] ?? 0);
        }

        return $this->identical[$this->fingerprint($value)] ?? 0;
    }

    private function same(
        mixed $value,
        mixed $other,
    ): bool {
        if ($this->strict) {
            return $value === $other;
        }

        if (
            is_numeric($value)
            && is_numeric($other)
        ) {
            return (float) $value === (float) $other;
        }

        if (
            is_scalar($value)
            && is_scalar($other)
        ) {
            return (string) $value === (string) $other;
        }

        return $value === $other;
    }

    private function fold(
        mixed $value,
    ): mixed {
        return ($this->ignoreCase && is_string($value))
            ? mb_strtolower($value)
            : $value;
    }

    /**
     * The key two numeric values share exactly when they are equal as floats.
     */
    private function numberKey(
        int|float|string $value,
    ): string {
        return (string) ((float) $value + 0.0);
    }

    /**
     * A string that two values share exactly when they are identical (`===`).
     */
    private function fingerprint(
        mixed $value,
    ): string {
        if (is_array($value)) {
            return 'a{' . implode(
                ';',
                array_map(
                    fn (int|string $key): string => serialize($key) . '=' . $this->fingerprint($value[$key]),
                    array_keys($value),
                ),
            ) . '}';
        }

        if (is_object($value)) {
            return 'o:' . spl_object_id($value);
        }

        return serialize($value);
    }
}
