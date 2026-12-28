<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * Finds what differs between the parameters and return types of two versions of one method.
 */
readonly class SignatureComparison
{
    private const string GAINED_DEFAULT = 'gained a default';

    /**
     * @return list<string>
     */
    public function compare(
        MethodSurface $old,
        MethodSurface $new,
    ): array {
        $pairs = $this->pairs($old->parameters, $new->parameters);
        $messages = [];
        // PHP checks an override against an abstract constructor (which one in an interface is), not any other.
        $unchecked = $new->name === '__construct'
            && !$new->abstract;

        if ($old->returnType !== $new->returnType) {
            $messages[] = 'return type changed ' . TypeName::fromTo($old->returnType, $new->returnType);
        }

        foreach ($old->parameters as $position => $parameter) {
            $replacement = $pairs[$position] ?? null;

            if ($replacement === null) {
                $messages[] = "parameter \$$parameter->name was removed";

                continue;
            }

            $current = $new->parameters[$replacement];

            if ($current->name !== $parameter->name) {
                $messages[] = "parameter \$$parameter->name was renamed to \$$current->name";
            }

            if ($current->type !== $parameter->type) {
                $types = TypeName::fromTo($parameter->type, $current->type);
                $messages[] = "parameter \$$parameter->name changed type $types";
            }

            $changes = $this->flagChanges($parameter, $current);

            // Every existing call still works.
            if ($unchecked) {
                $changes = array_diff($changes, [self::GAINED_DEFAULT]);
            }

            foreach ($changes as $change) {
                $messages[] = "parameter \$$parameter->name $change";
            }
        }

        $ordered = $pairs;
        sort($ordered);

        if (array_values($pairs) !== $ordered) {
            $messages[] = 'parameters were reordered';
        }

        $added = array_diff_key($new->parameters, array_flip($pairs));

        if ($unchecked) {
            $added = array_diff_key($added, $this->optionalTail($new->parameters, $added));
        }

        foreach ($added as $parameter) {
            $messages[] = "parameter \$$parameter->name was added";
        }

        return $messages;
    }

    /**
     * @return list<string>
     */
    private function flagChanges(
        ParameterSurface $old,
        ParameterSurface $new,
    ): array {
        return array_keys(array_filter([
            self::GAINED_DEFAULT => !$old->hasDefault
                && $new->hasDefault,
            'lost its default' => $old->hasDefault
                && !$new->hasDefault,
            'is now by reference' => !$old->byReference
                && $new->byReference,
            'is no longer by reference' => $old->byReference
                && !$new->byReference,
            'became variadic' => !$old->variadic
                && $new->variadic,
            'is no longer variadic' => $old->variadic
                && !$new->variadic,
        ]));
    }

    /**
     * Which new parameter each old one became: the one with its name, or else the one in its position when that
     * name is new (a rename). An old parameter without either was removed and has no entry.
     *
     * @param list<ParameterSurface> $old
     * @param list<ParameterSurface> $new
     * @return array<int, int> new position by old position
     */
    private function pairs(
        array $old,
        array $new,
    ): array {
        $oldNames = array_column($old, 'name');
        $newPositions = array_flip(array_column($new, 'name'));
        $pairs = [];

        foreach ($oldNames as $position => $name) {
            if (isset($newPositions[$name])) {
                $pairs[$position] = $newPositions[$name];
            } elseif (
                isset($new[$position])
                && !in_array($new[$position]->name, $oldNames, true)
            ) {
                $pairs[$position] = $position;
            }
        }

        return $pairs;
    }

    /**
     * The added optional parameters no existing one follows. A constructor may gain these:
     * PHP does not check it against an override, and no existing call changes meaning.
     *
     * @param list<ParameterSurface> $parameters
     * @param array<int, ParameterSurface> $added by position
     * @return array<int, ParameterSurface>
     */
    private function optionalTail(
        array $parameters,
        array $added,
    ): array {
        $tail = [];

        foreach (array_reverse($parameters, true) as $position => $parameter) {
            if (
                !isset($added[$position])
                || !$this->isOptional($parameter)
            ) {
                break;
            }

            $tail[$position] = $parameter;
        }

        return $tail;
    }

    private function isOptional(
        ParameterSurface $parameter,
    ): bool {
        return $parameter->hasDefault
            || $parameter->variadic;
    }
}
