<?php

declare(strict_types=1);

namespace Marko\Validation\Validation;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * @implements IteratorAggregate<string, array<string>>
 */
class ValidationErrors implements Countable, IteratorAggregate, JsonSerializable
{
    /**
     * @var array<string, list<string>>
     */
    private array $failedRules = [];

    /**
     * @param array<string, array<string>> $errors
     */
    public function __construct(
        private array $errors = [],
    ) {}

    public function add(
        string $field,
        string $message,
        ?string $rule = null,
    ): self {
        if (!isset($this->errors[$field])) {
            $this->errors[$field] = [];
        }

        $this->errors[$field][] = $message;

        if (
            $rule !== null
            && !in_array($rule, $this->failedRules[$field] ?? [], true)
        ) {
            $this->failedRules[$field][] = $rule;
        }

        return $this;
    }

    /**
     * The names of the rules that failed for a field, each once, in the order they first failed:
     * the short name of a built-in rule, the class name of any other. Errors that came from no
     * rule, or were rebuilt from an array, have none.
     *
     * @return list<string>
     */
    public function failedRules(
        string $field,
    ): array {
        return $this->failedRules[$field] ?? [];
    }

    public function has(
        string $field,
    ): bool {
        return isset($this->errors[$field])
            && $this->errors[$field] !== [];
    }

    /**
     * @return array<string>
     */
    public function get(
        string $field,
    ): array {
        return $this->errors[$field] ?? [];
    }

    public function first(
        string $field,
    ): ?string {
        return $this->errors[$field][0] ?? null;
    }

    /**
     * @return array<string, array<string>>
     */
    public function all(): array
    {
        return $this->errors;
    }

    /**
     * @return array<string>
     */
    public function keys(): array
    {
        return array_keys($this->errors);
    }

    public function isEmpty(): bool
    {
        return $this->errors === [];
    }

    public function isNotEmpty(): bool
    {
        return !$this->isEmpty();
    }

    public function count(): int
    {
        return array_sum(array_map('count', $this->errors));
    }

    /**
     * @return Traversable<string, array<string>>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->errors);
    }

    /**
     * An object, so that no errors encode as `{}` and never as `[]`.
     *
     * @return object{}
     */
    public function jsonSerialize(): mixed
    {
        return (object) $this->errors;
    }

    /**
     * @return array<string>
     */
    public function toFlatArray(): array
    {
        $messages = [];

        foreach ($this->errors as $field => $fieldMessages) {
            foreach ($fieldMessages as $message) {
                $messages[] = "$field: $message";
            }
        }

        return $messages;
    }
}
