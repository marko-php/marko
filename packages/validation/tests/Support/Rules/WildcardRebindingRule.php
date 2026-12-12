<?php

declare(strict_types=1);

namespace Marko\Validation\Tests\Support\Rules;

use Marko\Validation\Contracts\RuleInterface;
use Marko\Validation\Contracts\WildcardAwareRuleInterface;

/**
 * A wildcard-aware rule whose bound form is a rule of another class.
 */
readonly class WildcardRebindingRule implements WildcardAwareRuleInterface
{
    public function passes(
        string $field,
        mixed $value,
        array $data,
    ): bool {
        return false;
    }

    public function message(
        string $field,
        mixed $value,
    ): string {
        return "The $field field is unbound.";
    }

    public function forWildcardIndexes(
        string $key,
        array $indexes,
    ): RuleInterface {
        return new AlwaysFailingRule();
    }
}
