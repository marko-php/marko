<?php

declare(strict_types=1);

namespace Marko\Validation\Contracts;

use InvalidArgumentException;
use Marko\Validation\Exceptions\ValidationException;
use Marko\Validation\Validation\ValidationErrors;

interface ValidatorInterface
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, array<RuleInterface|string>> $rules
     * @param array<string, string|array<string, string>> $messages Custom messages: a rule name to text for every field with that rule, or a field to its rule names and text
     *
     * @throws InvalidArgumentException When the rules or the messages are invalid
     */
    public function validate(
        array $data,
        array $rules,
        array $messages = [],
    ): ValidationErrors;

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<RuleInterface|string>> $rules
     * @param array<string, string|array<string, string>> $messages Custom messages, as in validate()
     *
     * @throws ValidationException|InvalidArgumentException
     */
    public function validateOrFail(
        array $data,
        array $rules,
        array $messages = [],
    ): void;

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<RuleInterface|string>> $rules
     * @param array<string, string|array<string, string>> $messages Custom messages, as in validate()
     *
     * @throws InvalidArgumentException When the rules or the messages are invalid
     */
    public function passes(
        array $data,
        array $rules,
        array $messages = [],
    ): bool;

    /**
     * @param array<string, mixed> $data
     * @param array<string, array<RuleInterface|string>> $rules
     * @param array<string, string|array<string, string>> $messages Custom messages, as in validate()
     *
     * @throws InvalidArgumentException When the rules or the messages are invalid
     */
    public function fails(
        array $data,
        array $rules,
        array $messages = [],
    ): bool;
}
