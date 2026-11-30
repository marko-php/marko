<?php

declare(strict_types=1);

namespace Marko\Validation\Rules;

use InvalidArgumentException;
use Marko\Validation\Contracts\RuleInterface;
use Marko\Validation\Contracts\WildcardAwareRuleInterface;
use Marko\Validation\Validation\DistinctIndex;

/**
 * No other value matched by the same wildcard key equals this one (`items.*.sku`).
 *
 * By default numeric values compare by value (`1`, `"1"` and `"01"` are duplicates) and other
 * scalars by their string form. `strict` compares with `===`; `ignore_case` lowercases strings
 * first. Absent and null siblings are ignored. The key's values are counted once per validation,
 * so each element is checked with a lookup rather than against every sibling.
 */
readonly class Distinct implements WildcardAwareRuleInterface
{
    /** Shared by every copy bound to a field, so the key's values are counted once per validation */
    private DistinctIndex $index;

    /**
     * @param ?string $key The wildcard rules key whose values are compared; the validator sets
     *                     it through forWildcardIndexes()
     * @param ?DistinctIndex $index The index of the key's values, shared by the copies the validator binds
     */
    public function __construct(
        private bool $strict = false,
        private bool $ignoreCase = false,
        private ?string $key = null,
        ?DistinctIndex $index = null,
    ) {
        $this->index = $index ?? new DistinctIndex($strict, $ignoreCase);
    }

    /**
     * @throws InvalidArgumentException When the rule has not been bound to a wildcard key
     */
    public function passes(
        string $field,
        mixed $value,
        array $data,
    ): bool {
        if ($this->key === null) {
            throw new InvalidArgumentException(
                "The distinct rule has no wildcard key to compare $field against: validate it under a key such as items.*.sku",
            );
        }

        if (
            $value === null
            || $value === ''
        ) {
            return true;
        }

        return !$this->index->hasDuplicate($this->key, $data, $field, $value);
    }

    public function message(
        string $field,
        mixed $value,
    ): string {
        return "The $field field has a duplicate value.";
    }

    /**
     * @throws InvalidArgumentException When the key has no wildcard
     */
    public function forWildcardIndexes(
        string $key,
        array $indexes,
    ): RuleInterface {
        if (!in_array('*', explode('.', $key), true)) {
            throw new InvalidArgumentException(
                "The distinct rule compares the items of an array, so its key needs a wildcard such as items.*.sku; $key has none",
            );
        }

        return new self($this->strict, $this->ignoreCase, $key, $this->index);
    }
}
