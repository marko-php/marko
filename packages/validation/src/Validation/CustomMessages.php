<?php

declare(strict_types=1);

namespace Marko\Validation\Validation;

use InvalidArgumentException;
use Marko\Validation\Contracts\ParameterizedRuleInterface;
use Marko\Validation\Contracts\RuleInterface;

readonly class CustomMessages
{
    private const string PLACEHOLDER = '/(?<![A-Za-z0-9_]):([A-Za-z][A-Za-z0-9_]*)/';

    /**
     * @param array<string, string|array<string, string>> $messages
     */
    public function __construct(
        private array $messages,
    ) {}

    /**
     * @param array<string, list<RuleInterface>> $parsedRules The parsed rules of every rules key
     * @param array<string, list<RuleInterface>> $boundRules The same rules as forWildcardIndexes() returned them for the key's `*` indexes
     *
     * @throws InvalidArgumentException When a message is not text, names something that does not exist, or is for a rule with a parameter named `field`
     */
    public function assertValid(
        array $parsedRules,
        array $boundRules,
    ): void {
        $rulesInUse = $this->ruleNamesInUse($parsedRules);

        foreach ($this->messages as $key => $value) {
            $key = (string) $key;

            if (is_array($value)) {
                $this->assertFieldMessages($key, $value, $parsedRules);
            } elseif (!is_string($value)) {
                throw $this->notText($key, $value);
            } elseif (!in_array($key, $rulesInUse, true)) {
                throw new InvalidArgumentException(
                    "The custom messages name the rule \"$key\", which no field uses. Rules in use: "
                    . implode(', ', $rulesInUse) . '. A message for one field is written'
                    . " as ['email' => ['required' => '...']].",
                );
            }
        }

        $this->assertPlaceholders($parsedRules, $boundRules);
    }

    /**
     * The finished text for one failed rule, or null when no custom message applies.
     *
     * @param string $key The rules key, which may contain wildcards
     * @param string $field The concrete field
     * @param RuleInterface $parsedRule The rule as parsed, which gives the name
     * @param RuleInterface $boundRule The rule as forWildcardIndexes() returned it, which gives the parameters
     *
     * @throws InvalidArgumentException
     */
    public function messageFor(
        string $key,
        string $field,
        RuleInterface $parsedRule,
        RuleInterface $boundRule,
    ): ?string {
        $ruleName = RuleName::of($parsedRule);
        $template = $this->template($key, $ruleName);

        return $template === null
            ? null
            : $this->render($template, $field, $ruleName, $boundRule);
    }

    /**
     * Render the custom message of every rule that has one, with the rules key as the field.
     *
     * @param array<string, list<RuleInterface>> $parsedRules
     * @param array<string, list<RuleInterface>> $boundRules
     *
     * @throws InvalidArgumentException
     */
    private function assertPlaceholders(
        array $parsedRules,
        array $boundRules,
    ): void {
        foreach ($parsedRules as $key => $fieldRules) {
            $key = (string) $key;

            foreach ($fieldRules as $position => $rule) {
                $ruleName = RuleName::of($rule);
                $template = $this->template($key, $ruleName);

                if ($template !== null) {
                    $this->render($template, $key, $ruleName, $boundRules[$key][$position]);
                }
            }
        }
    }

    private function notText(
        string $key,
        mixed $value,
    ): InvalidArgumentException {
        return new InvalidArgumentException(
            "The custom message for \"$key\" must be text, " . get_debug_type($value) . ' given.',
        );
    }

    /**
     * @param array<string, list<RuleInterface>> $parsedRules
     *
     * @return list<string>
     */
    private function ruleNamesInUse(
        array $parsedRules,
    ): array {
        $names = [];

        foreach ($parsedRules as $fieldRules) {
            foreach ($fieldRules as $rule) {
                $names[] = RuleName::of($rule);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param array<string, mixed> $fieldMessages
     * @param array<string, list<RuleInterface>> $parsedRules
     *
     * @throws InvalidArgumentException
     */
    private function assertFieldMessages(
        string $field,
        array $fieldMessages,
        array $parsedRules,
    ): void {
        if (!isset($parsedRules[$field])) {
            throw new InvalidArgumentException(
                "The custom messages name the field \"$field\", which has no rules. Fields with rules: "
                . implode(', ', array_map(strval(?), array_keys($parsedRules))) . '.',
            );
        }

        $fieldRuleNames = array_map(RuleName::of(?), $parsedRules[$field]);

        foreach ($fieldMessages as $rule => $text) {
            $rule = (string) $rule;

            if (!is_string($text)) {
                throw $this->notText($rule, $text);
            }

            if (!in_array($rule, $fieldRuleNames, true)) {
                throw new InvalidArgumentException(
                    "The custom messages for the \"$field\" field name the rule \"$rule\", which the field does not have."
                    . ' Rules of the field: ' . implode(', ', $fieldRuleNames) . '.',
                );
            }
        }
    }

    private function template(
        string $key,
        string $name,
    ): ?string {
        $forField = $this->messages[$key] ?? null;

        if (
            is_array($forField)
            && isset($forField[$name])
        ) {
            return $forField[$name];
        }

        $forRule = $this->messages[$name] ?? null;

        return is_string($forRule) ? $forRule : null;
    }

    /**
     * @throws InvalidArgumentException
     */
    private function render(
        string $template,
        string $field,
        string $ruleName,
        RuleInterface $rule,
    ): string {
        $parameters = $rule instanceof ParameterizedRuleInterface
            ? $rule->parameters()
            : [];

        if (array_key_exists('field', $parameters)) {
            throw new InvalidArgumentException(
                'The parameter name "field" is reserved for the field name, but ' . $rule::class
                . ' returns it from parameters(). Rename that parameter to use a custom message with this rule.',
            );
        }

        $values = ['field' => $field] + $parameters;

        $text = preg_replace_callback(
            self::PLACEHOLDER,
            fn (array $match): string => (string) ($values[$match[1]]
                ?? throw $this->unknownPlaceholder($match[1], $field, $ruleName, array_keys($values))),
            $template,
        );

        if ($text === null) {
            throw new InvalidArgumentException(
                "Could not replace the placeholders of the custom message \"$template\": " . preg_last_error_msg(),
            );
        }

        return $text;
    }

    /**
     * @param list<string> $available
     */
    private function unknownPlaceholder(
        string $placeholder,
        string $field,
        string $ruleName,
        array $available,
    ): InvalidArgumentException {
        return new InvalidArgumentException(
            "The custom message for the \"$ruleName\" rule of the \"$field\" field uses :$placeholder,"
            . ' which the rule does not have. Placeholders of the rule: '
            . implode(', ', array_map(static fn (string $name): string => ":$name", $available)) . '.',
        );
    }
}
