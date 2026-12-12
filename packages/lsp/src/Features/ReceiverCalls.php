<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use PhpToken;

class ReceiverCalls
{
    private const array MEMBER_ACCESS = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];

    private const array PROMOTING_MODIFIERS = [
        T_PUBLIC,
        T_PROTECTED,
        T_PRIVATE,
        T_READONLY,
        T_PUBLIC_SET,
        T_PROTECTED_SET,
        T_PRIVATE_SET,
    ];

    /**
     * @param list<string> $methods Methods matched by name, on any receiver
     * @param list<string> $types Full class names; a `get` call counts only on a receiver of one of these
     * @return list<array{key: string, line: int, character: int}>
     */
    public function find(
        string $documentText,
        array $methods,
        array $types,
    ): array {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($documentText),
            fn (PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $types = array_map(strtolower(?), $types);
        $declared = $this->declarations($tokens);
        $calls = [];

        foreach ($tokens as $index => $token) {
            $key = $this->calledWithKey($tokens, $index);

            if ($key === null) {
                continue;
            }

            $method = $tokens[$index + 1]->text;

            if (
                !in_array($method, $methods, true)
                && !(
                    $method === 'get'
                    && in_array($this->receiverType($tokens, $index, $declared), $types, true)
                )
            ) {
                continue;
            }

            $lineStart = strrpos($documentText, "\n", $key->pos - strlen($documentText));
            $calls[] = [
                'key' => substr($key->text, 1, -1),
                'line' => $key->line - 1,
                'character' => $key->pos + 1 - ($lineStart === false ? 0 : $lineStart + 1),
            ];
        }

        return $calls;
    }

    /**
     * The key of the call `->method('key')` that starts with the token at $arrow, when arrow, method,
     * parenthesis and key are on one line, the key is not empty and is the whole first argument.
     *
     * @param list<PhpToken> $tokens
     */
    private function calledWithKey(
        array $tokens,
        int $arrow,
    ): ?PhpToken {
        $method = $tokens[$arrow + 1] ?? null;
        $key = $tokens[$arrow + 3] ?? null;

        if (
            !in_array($tokens[$arrow]->id, self::MEMBER_ACCESS, true)
            || $method?->id !== T_STRING
            || ($tokens[$arrow + 2]->text ?? null) !== '('
            || $key?->id !== T_CONSTANT_ENCAPSED_STRING
            || strlen($key->text) <= 2
            || $key->line !== $tokens[$arrow]->line
            || !in_array($tokens[$arrow + 4]->text ?? null, [',', ')'], true)
        ) {
            return null;
        }

        return $key;
    }

    /**
     * The type of the object before the arrow at $arrow: `$name` or `$this->name`.
     *
     * @param list<PhpToken> $tokens
     * @param array{variables: array<string, list<?string>>, properties: array<string, list<?string>>} $declared
     */
    private function receiverType(
        array $tokens,
        int $arrow,
        array $declared,
    ): ?string {
        $receiver = $tokens[$arrow - 1] ?? null;

        if ($receiver?->id === T_VARIABLE) {
            $before = $tokens[$arrow - 2] ?? null;

            if (
                $before?->id === T_DOUBLE_COLON
                || $before?->text === '$'
                || in_array($before?->id, self::MEMBER_ACCESS, true)
            ) {
                return null;
            }

            return $this->singleType($declared['variables'][substr($receiver->text, 1)] ?? []);
        }

        if (
            $receiver?->id === T_STRING
            && in_array($tokens[$arrow - 2]->id ?? null, self::MEMBER_ACCESS, true)
            && ($tokens[$arrow - 3]->text ?? null) === '$this'
        ) {
            return $this->singleType($declared['properties'][$receiver->text] ?? []);
        }

        return null;
    }

    /**
     * @param list<?string> $types
     */
    private function singleType(
        array $types,
    ): ?string {
        $distinct = array_unique($types);

        return count($distinct) === 1
            ? array_first($distinct)
            : null;
    }

    /**
     * Collects the type of every parameter, property and promoted parameter in the document.
     * A name can have several entries; an entry is null when its type is not a single class.
     *
     * @param list<PhpToken> $tokens
     * @return array{variables: array<string, list<?string>>, properties: array<string, list<?string>>}
     */
    private function declarations(
        array $tokens,
    ): array {
        $namespace = '';
        $imports = [];
        $variables = [];
        $properties = [];
        $braces = [];
        $groups = [];
        $classPending = false;
        $destructureEnd = 0;
        $namedInStatement = false;

        foreach ($tokens as $index => $token) {
            $atClassLevel = $groups === []
                && $braces !== []
                && end($braces);

            if (
                $token->id === T_NAMESPACE
                && in_array($tokens[$index + 1]->id ?? null, [T_STRING, T_NAME_QUALIFIED], true)
            ) {
                $namespace = $tokens[$index + 1]->text;
                $imports = [];
            } elseif (
                $token->id === T_USE
                && $braces === []
                && !in_array($tokens[$index + 1]->id ?? null, [T_FUNCTION, T_CONST], true)
                && ($tokens[$index + 1]->text ?? null) !== '('
            ) {
                $imports = [...$imports, ...$this->parseImports($tokens, $index + 1)];
            } elseif (
                in_array($token->id, [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true)
                && ($tokens[$index - 1]->id ?? null) !== T_DOUBLE_COLON
            ) {
                $classPending = true;
            } elseif (
                $token->text === '{'
                || $token->id === T_DOLLAR_OPEN_CURLY_BRACES
            ) {
                $braces[] = $classPending;
                $classPending = false;
            } elseif (
                $token->text === '}'
                && $braces !== []
            ) {
                array_pop($braces);
            } elseif (
                (
                    $token->text === '['
                    && !$this->isIndexAccess($tokens, $index)
                )
                || $token->id === T_LIST
            ) {
                $open = $token->id === T_LIST ? $index + 1 : $index;
                $close = $this->closingIndex($tokens, $open);

                if (($tokens[$close + 1]->text ?? null) === '=') {
                    $destructureEnd = max($destructureEnd, $close);
                }
            } elseif (
                $token->id === T_GLOBAL
                || (
                    $token->id === T_STATIC
                    && ($tokens[$index + 1]->id ?? null) === T_VARIABLE
                    && !$atClassLevel
                )
            ) {
                $namedInStatement = true;
            } elseif ($token->text === ';') {
                $namedInStatement = false;
            } elseif (
                $token->id === T_AS
                && end($groups) === 'foreach'
            ) {
                $groups[array_key_last($groups)] = 'foreach targets';
            } elseif ($token->text === '(') {
                $groups[] = $this->groupKind($tokens, $index);
            } elseif (
                $token->text === ')'
                && $groups !== []
            ) {
                array_pop($groups);
            } elseif ($token->id === T_VARIABLE) {
                $group = end($groups);
                $isParameter = $group === 'parameters';
                $isProperty = $atClassLevel;
                $name = substr($token->text, 1);

                if ($group === 'catch') {
                    $variables[$name][] = null;

                    continue;
                }

                if (
                    !$isParameter
                    && !$isProperty
                ) {
                    if (
                        $group !== 'use'
                        && (
                            $namedInStatement
                            || $index < $destructureEnd
                            || in_array('foreach targets', $groups, true)
                            || $this->isAssigned($tokens, $index)
                        )
                    ) {
                        $variables[$name][] = null;
                    }

                    continue;
                }

                [$type, $promoted] = $this->declaredType($tokens, $index, $namespace, $imports);

                if ($isParameter) {
                    $variables[$name][] = $type;
                }

                if (
                    $isProperty
                    || $promoted
                ) {
                    $properties[$name][] = $type;
                }
            }
        }

        return ['variables' => $variables, 'properties' => $properties];
    }

    /**
     * Whether the `[` at $index reads an element (`$items[0]`) rather than starting an array.
     *
     * @param list<PhpToken> $tokens
     */
    private function isIndexAccess(
        array $tokens,
        int $index,
    ): bool {
        $before = $tokens[$index - 1] ?? null;

        return $before !== null
            && (
                $this->isName($before)
                || in_array($before->id, [T_VARIABLE, T_CONSTANT_ENCAPSED_STRING], true)
                || in_array($before->text, [']', ')', '}'], true)
            );
    }

    /**
     * The index of the bracket that closes the one at $open, or the last token when it is never closed.
     *
     * @param list<PhpToken> $tokens
     */
    private function closingIndex(
        array $tokens,
        int $open,
    ): int {
        $closer = ($tokens[$open]->text ?? null) === '(' ? ')' : ']';
        $depth = 0;

        for ($index = $open; isset($tokens[$index]); $index++) {
            $depth += match ($tokens[$index]->text) {
                $tokens[$open]->text => 1,
                $closer => -1,
                default => 0,
            };

            if ($depth === 0) {
                return $index;
            }
        }

        return $index - 1;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function isAssigned(
        array $tokens,
        int $variable,
    ): bool {
        return ($tokens[$variable + 1]->id ?? null) === T_COALESCE_EQUAL
            || (
                ($tokens[$variable + 1]->text ?? null) === '='
                && ($tokens[$variable - 1]->id ?? null) !== T_DOUBLE_COLON
            );
    }

    /**
     * What the parenthesis at $index opens: the parameters of a function, method, closure or
     * arrow function, a catch clause, a closure's `use` list, or anything else.
     *
     * @param list<PhpToken> $tokens
     */
    private function groupKind(
        array $tokens,
        int $index,
    ): string {
        $before = $tokens[$index - 1]->id ?? null;
        $isNamedFunction = ($tokens[$index - 2]->id ?? null) === T_FUNCTION
            || (
                ($tokens[$index - 3]->id ?? null) === T_FUNCTION
                && ($tokens[$index - 2]->id ?? null) === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG
            );

        return match (true) {
            $before === T_FUNCTION,
            $before === T_FN,
            $isNamedFunction => 'parameters',
            $before === T_CATCH => 'catch',
            $before === T_FOREACH => 'foreach',
            $before === T_USE => 'use',
            default => 'other',
        };
    }

    /**
     * Reads the type in front of the variable at $variable, up to the previous `,`, `(`, `;`, `{`, `}` or attribute.
     *
     * @param list<PhpToken> $tokens
     * @param array<string, string> $imports lowercase alias => full class name
     * @return array{0: ?string, 1: bool} the lowercase full class name or null, and whether a modifier promotes it
     */
    private function declaredType(
        array $tokens,
        int $variable,
        string $namespace,
        array $imports,
    ): array {
        $type = [];
        $promoted = false;
        $single = true;

        for ($index = $variable - 1; isset($tokens[$index]); $index--) {
            $token = $tokens[$index];

            if (in_array($token->text, [',', '(', ')', ';', '{', '}', ']'], true)) {
                break;
            }

            if (in_array($token->id, self::PROMOTING_MODIFIERS, true)) {
                $promoted = true;
            } elseif (in_array($token->id, [T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_ELLIPSIS], true)) {
                $single = false;
            } elseif (!in_array($token->id, [T_STATIC, T_VAR, T_ABSTRACT, T_FINAL], true)) {
                array_unshift($type, $token);
            }
        }

        $name = $single
            ? $this->singleClass($type)
            : null;

        return [
            $name === null ? null : strtolower($this->resolve($name, $namespace, $imports)),
            $promoted,
        ];
    }

    /**
     * The class of a type that is `Name`, `?Name`, `Name|null` or `null|Name`.
     *
     * @param list<PhpToken> $type
     */
    private function singleClass(
        array $type,
    ): ?PhpToken {
        $isNull = fn (PhpToken $token): bool => strtolower($token->text) === 'null';
        $shape = implode(' ', array_map(
            fn (PhpToken $token): string => match (true) {
                $isNull($token) => 'null',
                $this->isName($token) => 'name',
                default => $token->text,
            },
            $type,
        ));

        if (!in_array($shape, ['name', '? name', 'name | null', 'null | name'], true)) {
            return null;
        }

        return array_find($type, fn (PhpToken $token): bool => $this->isName($token)
            && !$isNull($token));
    }

    /**
     * Reads the items of one `use` statement, starting after the `use` keyword.
     *
     * @param list<PhpToken> $tokens
     * @return array<string, string> lowercase alias => full class name
     */
    private function parseImports(
        array $tokens,
        int $start,
    ): array {
        $imports = [];
        $prefix = '';

        for ($index = $start; isset($tokens[$index])
            && $tokens[$index]->text !== ';'; $index++) {
            $token = $tokens[$index];

            if ($token->id === T_NS_SEPARATOR) {
                $prefix = ltrim($tokens[$index - 1]->text, '\\') . '\\';
            } elseif ($token->text === '}') {
                $prefix = '';
            } elseif (
                $this->isName($token)
                && ($tokens[$index + 1]->id ?? null) !== T_NS_SEPARATOR
            ) {
                $name = $prefix . ltrim($token->text, '\\');
                $hasAlias = ($tokens[$index + 1]->id ?? null) === T_AS;
                $alias = $hasAlias
                    ? $tokens[$index + 2]->text
                    : array_last(explode('\\', $name));
                $imports[strtolower($alias)] = $name;
                $index += $hasAlias ? 2 : 0;
            }
        }

        return $imports;
    }

    private function isName(
        PhpToken $token,
    ): bool {
        return in_array(
            $token->id,
            [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE],
            true,
        );
    }

    /**
     * @param array<string, string> $imports lowercase alias => full class name
     */
    private function resolve(
        PhpToken $name,
        string $namespace,
        array $imports,
    ): string {
        if ($name->id === T_NAME_FULLY_QUALIFIED) {
            return ltrim($name->text, '\\');
        }

        if ($name->id === T_NAME_RELATIVE) {
            return $namespace . substr($name->text, strlen('namespace'));
        }

        $first = explode('\\', $name->text, 2);
        $head = $imports[strtolower($first[0])] ?? ($namespace === '' ? $first[0] : $namespace . '\\' . $first[0]);

        return isset($first[1]) ? $head . '\\' . $first[1] : $head;
    }
}
