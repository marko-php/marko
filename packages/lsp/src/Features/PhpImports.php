<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use PhpToken;

readonly class PhpImports
{
    /**
     * Reads the items of one `use` statement, starting after the `use` keyword.
     *
     * @param list<PhpToken> $tokens
     * @return array<string, string> alias as written => full class name
     */
    public function parse(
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
                $imports[$alias] = $name;
                $index += $hasAlias ? 2 : 0;
            }
        }

        return $imports;
    }

    public function isName(
        PhpToken $token,
    ): bool {
        return in_array(
            $token->id,
            [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE],
            true,
        );
    }

    /**
     * @param array<string, string> $imports alias as written => full class name
     */
    public function resolve(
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
        $head = array_change_key_case($imports)[strtolower($first[0])]
            ?? ($namespace === '' ? $first[0] : $namespace . '\\' . $first[0]);

        return isset($first[1]) ? $head . '\\' . $first[1] : $head;
    }
}
