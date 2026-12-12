<?php

declare(strict_types=1);

namespace Marko\Validation\Validation;

use InvalidArgumentException;
use Marko\Core\Support\ErrorCapture;
use Marko\Validation\Contracts\NumericAwareRuleInterface;
use Marko\Validation\Contracts\RuleInterface;
use Marko\Validation\Rules\Accepted;
use Marko\Validation\Rules\After;
use Marko\Validation\Rules\AfterOrEqual;
use Marko\Validation\Rules\Alpha;
use Marko\Validation\Rules\AlphaNumeric;
use Marko\Validation\Rules\ArrayType;
use Marko\Validation\Rules\Before;
use Marko\Validation\Rules\BeforeOrEqual;
use Marko\Validation\Rules\Between;
use Marko\Validation\Rules\Boolean;
use Marko\Validation\Rules\Confirmed;
use Marko\Validation\Rules\Date;
use Marko\Validation\Rules\Declined;
use Marko\Validation\Rules\Different;
use Marko\Validation\Rules\Digits;
use Marko\Validation\Rules\DigitsBetween;
use Marko\Validation\Rules\Distinct;
use Marko\Validation\Rules\Email;
use Marko\Validation\Rules\File;
use Marko\Validation\Rules\Image;
use Marko\Validation\Rules\In;
use Marko\Validation\Rules\Integer;
use Marko\Validation\Rules\Json;
use Marko\Validation\Rules\ListType;
use Marko\Validation\Rules\Max;
use Marko\Validation\Rules\MaxSize;
use Marko\Validation\Rules\Mimes;
use Marko\Validation\Rules\MimeTypes;
use Marko\Validation\Rules\Min;
use Marko\Validation\Rules\MinSize;
use Marko\Validation\Rules\NotIn;
use Marko\Validation\Rules\Nullable;
use Marko\Validation\Rules\Numeric;
use Marko\Validation\Rules\Present;
use Marko\Validation\Rules\Prohibited;
use Marko\Validation\Rules\Regex;
use Marko\Validation\Rules\Required;
use Marko\Validation\Rules\RequiredIf;
use Marko\Validation\Rules\RequiredUnless;
use Marko\Validation\Rules\RequiredWith;
use Marko\Validation\Rules\RequiredWithout;
use Marko\Validation\Rules\Same;
use Marko\Validation\Rules\Size;
use Marko\Validation\Rules\Sometimes;
use Marko\Validation\Rules\StringType;
use Marko\Validation\Rules\Ulid;
use Marko\Validation\Rules\Url;
use Marko\Validation\Rules\Uuid;

class RuleParser
{
    private const string SPLIT_PATTERN_HINT = ". A pattern containing | must be its own entry in an array of rules, e.g. ['required', 'regex:/^(a|b)$/']";

    private const string ENTRY_PATTERN_HINT = ". A regex entry in an array is one pattern, so other rules go in their own entries, e.g. ['regex:/^a$/', 'required']";

    /**
     * @return array<RuleInterface>
     *
     * @throws InvalidArgumentException When the rules are not a string, an array or a RuleInterface, or a rule is invalid
     */
    public function parse(
        mixed $rules,
    ): array {
        if ($rules instanceof RuleInterface) {
            return [$rules];
        }

        if (is_string($rules)) {
            return $this->applyNumericMode($this->parseString($rules));
        }

        if (is_array($rules)) {
            return $this->applyNumericMode($this->parseArray($rules));
        }

        throw new InvalidArgumentException(
            'Rules must be a rule string, an array of rules or a RuleInterface, got '
            . get_debug_type($rules)
            . ': use [] for a field without rules',
        );
    }

    /**
     * Size rules compare numeric strings by value only when the field is declared numeric;
     * otherwise `string|min:8` would accept the password `"9"`.
     *
     * @param array<RuleInterface> $rules
     *
     * @return array<RuleInterface>
     */
    private function applyNumericMode(
        array $rules,
    ): array {
        $isNumeric = array_any(
            $rules,
            static fn (RuleInterface $rule): bool => $rule instanceof Numeric
                || $rule instanceof Integer,
        );

        if (!$isNumeric) {
            return $rules;
        }

        return array_map(
            static fn (RuleInterface $rule): RuleInterface => $rule instanceof NumericAwareRuleInterface
                ? $rule->asNumeric()
                : $rule,
            $rules,
        );
    }

    /**
     * @return array<RuleInterface>
     *
     * @throws InvalidArgumentException
     */
    private function parseString(
        string $rules,
    ): array {
        $parsed = [];
        $ruleStrings = explode('|', $rules);
        $hint = count($ruleStrings) > 1
            ? self::SPLIT_PATTERN_HINT
            : '';

        foreach ($ruleStrings as $rule) {
            $parsed[] = $this->parseRule(trim($rule), $hint);
        }

        return $parsed;
    }

    /**
     * @param array<mixed> $rules
     *
     * @return array<RuleInterface>
     *
     * @throws InvalidArgumentException When an entry is not a rule string or a RuleInterface, or a rule is invalid
     */
    private function parseArray(
        array $rules,
    ): array {
        $parsed = [];

        foreach ($rules as $rule) {
            if ($rule instanceof RuleInterface) {
                $parsed[] = $rule;
            } elseif (is_string($rule)) {
                $parsed = [
                    ...$parsed,
                    ...(str_starts_with(ltrim($rule), 'regex:')
                        ? [$this->parseRule(trim($rule), str_contains($rule, '|') ? self::ENTRY_PATTERN_HINT : '')]
                        : $this->parseString($rule)),
                ];
            } else {
                throw new InvalidArgumentException(
                    'A list of rules may hold rule strings and RuleInterface objects, got '
                    . get_debug_type($rule)
                    . ($rule === null ? ': remove it with array_filter() when a condition leaves it out' : ''),
                );
            }
        }

        return $parsed;
    }

    /**
     * Like min and max, a file size limit never defaults: a missing limit is a bug in the rule string.
     *
     * @param array<?string> $params
     *
     * @throws InvalidArgumentException
     */
    private function kilobytes(
        string $name,
        array $params,
    ): float {
        return $this->number($params[0] ?? null, "The $name rule needs a size in kilobytes, e.g. $name:2048");
    }

    /**
     * @throws InvalidArgumentException With $message when the parameter is missing or not numeric
     */
    private function number(
        ?string $parameter,
        string $message,
    ): float {
        if (
            $parameter === null
            || !is_numeric(trim($parameter))
        ) {
            throw new InvalidArgumentException($message);
        }

        return (float) $parameter;
    }

    /**
     * @param array<?string> $params
     *
     * @throws InvalidArgumentException
     */
    private function between(
        array $params,
    ): Between {
        $message = 'The between rule needs a minimum and maximum number, e.g. between:1,100';

        return new Between(
            $this->number($params[0] ?? null, $message),
            $this->number($params[1] ?? null, $message),
        );
    }

    /**
     * @throws InvalidArgumentException With $message when the parameter is missing or empty
     */
    private function text(
        ?string $parameter,
        string $message,
    ): string {
        if (
            $parameter === null
            || $parameter === ''
        ) {
            throw new InvalidArgumentException($message);
        }

        return $parameter;
    }

    /**
     * `in:` has no values, `in:""` lists one empty string.
     *
     * @param array<?string> $params
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException With $message when no value is given
     */
    private function values(
        array $params,
        string $message,
    ): array {
        if (
            $params === []
            || $params === [null]
        ) {
            throw new InvalidArgumentException($message);
        }

        return $this->strings($params);
    }

    /**
     * @throws InvalidArgumentException With $message when the parameter is missing or not a whole number
     */
    private function wholeNumber(
        ?string $parameter,
        string $message,
    ): int {
        if (
            $parameter === null
            || preg_match('/^[0-9]+$/D', trim($parameter)) !== 1
        ) {
            throw new InvalidArgumentException($message);
        }

        return (int) $parameter;
    }

    /**
     * @param array<?string> $params
     *
     * @throws InvalidArgumentException
     */
    private function uuid(
        array $params,
    ): Uuid {
        if (!isset($params[0])) {
            return new Uuid();
        }

        return new Uuid(
            $this->wholeNumber($params[0], 'The uuid rule takes a version number from 1 to 8, e.g. uuid:4'),
        );
    }

    /**
     * @param array<?string> $params
     *
     * @throws InvalidArgumentException
     */
    private function digitsBetween(
        array $params,
    ): DigitsBetween {
        $message = 'The digits_between rule needs a minimum and maximum number of digits, e.g. digits_between:4,6';

        return new DigitsBetween(
            $this->wholeNumber($params[0] ?? null, $message),
            $this->wholeNumber($params[1] ?? null, $message),
        );
    }

    /**
     * @param array<?string> $params
     *
     * @throws InvalidArgumentException When an option is not strict or ignore_case
     */
    private function distinct(
        array $params,
    ): Distinct {
        $options = array_map(static fn (?string $option): string => trim((string) $option), $params);
        $unknown = array_diff($options, ['strict', 'ignore_case']);

        if ($unknown !== []) {
            throw new InvalidArgumentException(
                'Unknown distinct option: ' . implode(', ', $unknown) . ' (use strict, ignore_case or both)',
            );
        }

        return new Distinct(
            strict: in_array('strict', $options, true),
            ignoreCase: in_array('ignore_case', $options, true),
        );
    }

    /**
     * The parameters as strings.
     *
     * @param array<?string> $params
     *
     * @return list<string>
     */
    private function strings(
        array $params,
    ): array {
        return array_values(array_map(static fn (?string $param): string => (string) $param, $params));
    }

    /**
     * @throws InvalidArgumentException When the pattern does not compile
     */
    private function regex(
        string $pattern,
        string $hint,
    ): Regex {
        $reason = null;

        if (ErrorCapture::run($reason, fn (): int|false => preg_match($pattern, '')) === false) {
            throw new InvalidArgumentException(
                "The regex rule's pattern $pattern does not compile: " . ($reason ?? preg_last_error_msg()) . $hint,
            );
        }

        return new Regex($pattern);
    }

    /**
     * @param string $hint Appended to the message of a regex pattern that does not compile
     *
     * @throws InvalidArgumentException
     */
    private function parseRule(
        string $rule,
        string $hint,
    ): RuleInterface {
        if (str_contains($rule, ':')) {
            [$name, $parameters] = explode(':', $rule, 2);
            $params = in_array($name, ['regex', 'date'], true)
                ? [$parameters]
                : str_getcsv($parameters, ',', '"', '');
        } else {
            $name = $rule;
            $params = [];
        }

        return match ($name) {
            'required' => new Required(),
            'email' => new Email(),
            'url' => new Url(...array_map(strval(...), $params)),
            'numeric' => new Numeric(),
            'integer' => new Integer(),
            'string' => new StringType(),
            'array' => new ArrayType(),
            'boolean', 'bool' => new Boolean(),
            'alpha' => new Alpha(),
            'alpha_num' => new AlphaNumeric(),
            'confirmed' => new Confirmed(),
            'nullable' => new Nullable(),
            'sometimes' => new Sometimes(),
            'present' => new Present(),
            'prohibited' => new Prohibited(),
            'accepted' => new Accepted(),
            'declined' => new Declined(),
            'required_if' => new RequiredIf(
                (string) ($params[0] ?? ''),
                ...$this->strings(array_slice($params, 1)),
            ),
            'required_unless' => new RequiredUnless(
                (string) ($params[0] ?? ''),
                ...$this->strings(array_slice($params, 1)),
            ),
            'required_with' => new RequiredWith(...$this->strings($params)),
            'required_without' => new RequiredWithout(...$this->strings($params)),
            'min' => new Min($this->number($params[0] ?? null, 'The min rule needs a number, e.g. min:5')),
            'max' => new Max($this->number($params[0] ?? null, 'The max rule needs a number, e.g. max:255')),
            'between' => $this->between($params),
            'in' => new In(...$this->values($params, 'The in rule needs at least one value, e.g. in:draft,published')),
            'not_in' => new NotIn(
                ...$this->values($params, 'The not_in rule needs at least one value, e.g. not_in:admin,root'),
            ),
            'same' => new Same($this->text($params[0] ?? null, 'The same rule needs a field, e.g. same:other_field')),
            'different' => new Different(
                $this->text($params[0] ?? null, 'The different rule needs a field, e.g. different:other_field'),
            ),
            'regex' => $this->regex(
                $this->text($params[0] ?? null, 'The regex rule needs a pattern, e.g. regex:/^\d{3}$/'),
                $hint,
            ),
            'date' => new Date(($params[0] ?? '') === '' ? null : $params[0]),
            'file' => new File(),
            'image' => new Image(),
            'mimes' => new Mimes(...array_map(strval(...), $params)),
            'mimetypes' => new MimeTypes(...array_map(strval(...), $params)),
            'max_size' => new MaxSize($this->kilobytes($name, $params)),
            'min_size' => new MinSize($this->kilobytes($name, $params)),
            'uuid' => $this->uuid($params),
            'ulid' => new Ulid(),
            'json' => new Json(),
            'list' => new ListType(),
            'digits' => new Digits(
                $this->wholeNumber($params[0] ?? null, 'The digits rule needs a number of digits, e.g. digits:4'),
            ),
            'digits_between' => $this->digitsBetween($params),
            'size' => new Size($this->number($params[0] ?? null, 'The size rule needs a size, e.g. size:10')),
            'after' => new After((string) ($params[0] ?? '')),
            'after_or_equal' => new AfterOrEqual((string) ($params[0] ?? '')),
            'before' => new Before((string) ($params[0] ?? '')),
            'before_or_equal' => new BeforeOrEqual((string) ($params[0] ?? '')),
            'distinct' => $this->distinct($params),
            'enum' => throw new InvalidArgumentException(
                'The enum rule has no string form: use Enum::of(YourEnum::class) in an array of rules',
            ),
            'exists', 'unique' => throw new InvalidArgumentException(
                "The $name rule has no string form, because it would name a table and columns that the entity's "
                . 'metadata already knows: inject Marko\\Validation\\Rules\\RecordRules and use '
                . ($name === 'exists' ? 'RecordRules::exists(YourEntity::class)' : "RecordRules::unique(YourEntity::class, 'property')")
                . ' in an array of rules (needs marko/validation-database)',
            ),
            default => throw new InvalidArgumentException("Unknown validation rule: $name"),
        };
    }
}
