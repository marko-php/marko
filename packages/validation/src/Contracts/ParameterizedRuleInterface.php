<?php

declare(strict_types=1);

namespace Marko\Validation\Contracts;

/**
 * A rule whose own parameters a custom message can show, such as `:max` for `max:255`.
 *
 * The keys are the placeholder names without the colon. Each starts with a letter followed by
 * letters, digits or `_`, and `field` is reserved for the field name. A rule leaves out an
 * optional parameter it was not given. A rule that does not implement this interface still
 * works, and its custom messages can use only `:field`.
 */
interface ParameterizedRuleInterface extends RuleInterface
{
    /**
     * @return array<string, string|int|float>
     */
    public function parameters(): array;
}
