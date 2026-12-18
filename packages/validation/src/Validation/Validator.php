<?php

declare(strict_types=1);

namespace Marko\Validation\Validation;

use InvalidArgumentException;
use Marko\Validation\Contracts\ImplicitRuleInterface;
use Marko\Validation\Contracts\MultiMessageRuleInterface;
use Marko\Validation\Contracts\RuleInterface;
use Marko\Validation\Contracts\ValidatorInterface;
use Marko\Validation\Contracts\WildcardAwareRuleInterface;
use Marko\Validation\Exceptions\ValidationException;
use Marko\Validation\Rules\Nullable;
use Marko\Validation\Rules\Sometimes;

readonly class Validator implements ValidatorInterface
{
    public function __construct(
        private RuleParser $parser = new RuleParser(),
    ) {}

    /**
     * A rules key containing `*` is expanded against the data, so errors are keyed by the
     * concrete path (`photos.1`, `items.0.name`).
     *
     * Invalid rules and invalid custom messages are reported before any data is checked.
     *
     * @throws InvalidArgumentException When the rules of a field are invalid (the message names the field), a cross-field rule has more wildcards than its key, or a custom message is invalid (not text, or for a field, rule or placeholder that does not exist)
     */
    public function validate(
        array $data,
        array $rules,
        array $messages = [],
    ): ValidationErrors {
        $errors = new ValidationErrors();
        $customMessages = new CustomMessages($messages);
        $allParsedRules = [];
        $allBoundRules = [];

        foreach ($rules as $key => $fieldRules) {
            $key = (string) $key;

            try {
                $parsedRules = $this->parser->parse($fieldRules);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(
                    "Invalid rules for the $key field: " . $e->getMessage(),
                    previous: $e,
                );
            }

            $allBoundRules[$key] = $this->bindWildcards($key, $parsedRules);
            $allParsedRules[$key] = $parsedRules;
        }

        $customMessages->assertValid($allParsedRules, $allBoundRules);

        foreach ($allParsedRules as $key => $parsedRules) {
            $key = (string) $key;

            if (!str_contains($key, '*')) {
                $this->validateField($key, $key, [], $data, $parsedRules, $errors, $customMessages);

                continue;
            }

            foreach ($this->expand($key, explode('.', $key), $data, '', [], $errors) as [$field, $indexes]) {
                $this->validateField($key, $field, $indexes, $data, $parsedRules, $errors, $customMessages);
            }
        }

        return $errors;
    }

    /**
     * @throws ValidationException|InvalidArgumentException
     */
    public function validateOrFail(
        array $data,
        array $rules,
        array $messages = [],
    ): void {
        $errors = $this->validate($data, $rules, $messages);

        if ($errors->isNotEmpty()) {
            throw ValidationException::withErrors($errors);
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function passes(
        array $data,
        array $rules,
        array $messages = [],
    ): bool {
        return $this->validate($data, $rules, $messages)->isEmpty();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function fails(
        array $data,
        array $rules,
        array $messages = [],
    ): bool {
        return !$this->passes($data, $rules, $messages);
    }

    /**
     * @param string $key The rules key, which may contain wildcards
     * @param string $field The concrete field being validated
     * @param list<string> $indexes The array keys the key's wildcards matched, in order
     * @param array<RuleInterface> $parsedRules
     * @param array<array-key, mixed> $data
     *
     * @throws InvalidArgumentException
     */
    private function validateField(
        string $key,
        string $field,
        array $indexes,
        array $data,
        array $parsedRules,
        ValidationErrors $errors,
        CustomMessages $customMessages,
    ): void {
        $ruleNames = array_map(RuleName::of(?), $parsedRules);
        $unboundRules = $parsedRules;
        $parsedRules = $this->bind($key, $indexes, $parsedRules);

        // A field marked sometimes is validated only when its key is present
        if (
            $this->hasRule($parsedRules, Sometimes::class)
            && !DataPath::has($data, $field)
        ) {
            return;
        }

        $value = DataPath::get($data, $field);
        $isEmpty = EmptyValue::is($value);

        // If nullable and value is null/empty, skip every rule
        if (
            $isEmpty
            && $this->hasRule($parsedRules, Nullable::class)
        ) {
            return;
        }

        // An empty value runs only the implicit rules, unless one of them requires a value
        $runsAllRules = !$isEmpty
            || array_any(
                $parsedRules,
                static fn (RuleInterface $rule): bool => $rule instanceof ImplicitRuleInterface
                && $rule->requiresValue($field, $data),
            );

        foreach ($parsedRules as $position => $rule) {
            // Skip the meta rules
            if (
                $rule instanceof Nullable
                || $rule instanceof Sometimes
            ) {
                continue;
            }

            if (
                !$runsAllRules
                && !$rule instanceof ImplicitRuleInterface
            ) {
                continue;
            }

            if ($rule->passes($field, $value, $data)) {
                continue;
            }

            $custom = $customMessages->messageFor($key, $field, $unboundRules[$position], $rule);

            if ($custom !== null) {
                $errors->add($field, $custom, $ruleNames[$position]);

                continue;
            }

            $messages = $rule instanceof MultiMessageRuleInterface
                ? $rule->messages($field, $value)
                : [$rule->message($field, $value)];

            foreach ($messages as $message) {
                $errors->add($field, $message, $ruleNames[$position]);
            }
        }
    }

    /**
     * Expand a rules key such as `items.*.name` into the concrete fields present in the data
     * (`items.0.name`, `items.1.name`, ...), each with the indexes its wildcards matched.
     * A `*` segment is always a wildcard. Over an absent or empty value it expands to nothing;
     * over any other non-array value it records an error under the path reached, so a rule
     * the data cannot reach never passes silently. An element key that contains `.` or equals
     * `*` cannot be addressed as a path, so it is skipped and the parent field gets one error,
     * however many such keys it has; the other elements are still validated.
     *
     * @param list<string> $segments The key's segments still to walk
     * @param list<string> $indexes The indexes matched so far
     *
     * @return list<array{string, list<string>}>
     */
    private function expand(
        string $key,
        array $segments,
        mixed $value,
        string $prefix,
        array $indexes,
        ValidationErrors $errors,
    ): array {
        if ($segments === []) {
            return [[$prefix, $indexes]];
        }

        $segment = array_shift($segments);

        if ($segment !== '*') {
            $next = (is_array($value) && array_key_exists($segment, $value))
                ? $value[$segment]
                : null;

            return $this->expand($key, $segments, $next, $this->join($prefix, $segment), $indexes, $errors);
        }

        if (EmptyValue::is($value)) {
            return [];
        }

        if (!is_array($value)) {
            $errors->add($prefix, "The $prefix field must be an array to apply the $key rules.");

            return [];
        }

        $fields = [];
        $hasInvalidKey = false;

        foreach (array_keys($value) as $index) {
            $index = (string) $index;

            if (
                str_contains($index, '.')
                || $index === '*'
            ) {
                $hasInvalidKey = true;

                continue;
            }

            // Append one by one: spreading the list so far into a new one is quadratic
            foreach (
                $this->expand(
                    $key,
                    $segments,
                    $value[$index],
                    $this->join($prefix, $index),
                    [...$indexes, $index],
                    $errors,
                ) as $expanded
            ) {
                $fields[] = $expanded;
            }
        }

        if ($hasInvalidKey) {
            $errors->add($prefix, "The $prefix field contains a key that cannot be validated.");
        }

        return $fields;
    }

    /**
     * Bind every cross-field rule to the key's wildcards up front, so a reference with more
     * wildcards than the key fails even when the data has no rows to expand. The bound rules
     * are what a custom message reads its parameters from before any data is checked.
     *
     * @param array<RuleInterface> $parsedRules
     *
     * @return array<RuleInterface>
     *
     * @throws InvalidArgumentException
     */
    private function bindWildcards(
        string $key,
        array $parsedRules,
    ): array {
        $wildcards = array_fill(0, count(array_keys(explode('.', $key), '*', true)), '*');

        return $this->bind($key, $wildcards, $parsedRules);
    }

    /**
     * @param list<string> $indexes The array keys the key's wildcards matched, in order
     * @param array<RuleInterface> $parsedRules
     *
     * @return array<RuleInterface>
     *
     * @throws InvalidArgumentException
     */
    private function bind(
        string $key,
        array $indexes,
        array $parsedRules,
    ): array {
        return array_map(
            static fn (RuleInterface $rule): RuleInterface => $rule instanceof WildcardAwareRuleInterface
                ? $rule->forWildcardIndexes($key, $indexes)
                : $rule,
            $parsedRules,
        );
    }

    private function join(
        string $prefix,
        string $segment,
    ): string {
        return $prefix === '' ? $segment : "$prefix.$segment";
    }

    /**
     * @param array<RuleInterface> $rules
     * @param class-string<RuleInterface> $class
     */
    private function hasRule(
        array $rules,
        string $class,
    ): bool {
        return array_any($rules, static fn (RuleInterface $rule): bool => $rule instanceof $class);
    }
}
