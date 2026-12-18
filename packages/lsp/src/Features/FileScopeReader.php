<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use PhpToken;

readonly class FileScopeReader
{
    public function __construct(
        private PhpImports $phpImports = new PhpImports(),
    ) {}

    /**
     * Reads the namespace and imports in force at a byte offset of the document.
     */
    public function read(
        string $text,
        int $limit,
    ): FileScope {
        $all = array_filter(
            PhpToken::tokenize($text),
            fn (PhpToken $token): bool => $token->pos < $limit,
        );
        $openTag = array_find($all, fn (PhpToken $token): bool => $token->id === T_OPEN_TAG);
        $tokens = array_values(array_filter(
            $all,
            fn (PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $namespace = '';
        $imports = [];
        $classImports = [];
        $braces = [];
        $namespacePending = false;
        $declarePending = false;
        $namespaceAnchor = null;
        $declareAnchor = null;

        foreach ($tokens as $index => $token) {
            if (
                $token->id === T_NAMESPACE
                && (
                    in_array($tokens[$index + 1]->id ?? null, [T_STRING, T_NAME_QUALIFIED], true)
                    || ($tokens[$index + 1]->text ?? null) === '{'
                )
            ) {
                $namespace = $tokens[$index + 1]->text === '{'
                    ? ''
                    : $tokens[$index + 1]->text;
                $imports = [];
                $classImports = [];
                $namespacePending = true;
            } elseif ($token->id === T_DECLARE) {
                $declarePending = true;
            } elseif (
                $token->text === ';'
                && $namespacePending
            ) {
                $namespaceAnchor = ['offset' => $token->pos + 1, 'prefix' => "\n\n"];
                $namespacePending = false;
            } elseif (
                $token->text === ';'
                && $declarePending
            ) {
                $declareAnchor = ['offset' => $token->pos + 1, 'prefix' => "\n\n"];
                $declarePending = false;
            } elseif (
                $token->text === '{'
                || $token->id === T_DOLLAR_OPEN_CURLY_BRACES
            ) {
                $braces[] = $namespacePending;

                if ($namespacePending) {
                    $namespaceAnchor = ['offset' => $token->pos + 1, 'prefix' => "\n"];
                    $namespacePending = false;
                }
            } elseif ($token->text === '}') {
                if (array_pop($braces) === true) {
                    $namespace = '';
                    $imports = [];
                    $classImports = [];
                    $namespaceAnchor = null;
                }
            } elseif (
                $token->id === T_USE
                && !in_array(false, $braces, true)
                && !in_array($tokens[$index + 1]->id ?? null, [T_FUNCTION, T_CONST], true)
                && ($tokens[$index + 1]->text ?? null) !== '('
            ) {
                $statement = $this->phpImports->parse($tokens, $index + 1);
                $imports = [...$imports, ...$statement];

                if ($statement === []) {
                    continue;
                }

                $semicolon = array_find_key(
                    $tokens,
                    fn (PhpToken $candidate, int $position): bool => $position > $index
                        && $candidate->text === ';',
                );
                $classImports[] = [
                    'class' => array_first($statement),
                    'start' => $token->pos,
                    'end' => ($semicolon === null ? $token->pos : $tokens[$semicolon]->pos) + 1,
                ];
            }
        }

        $openTagAnchor = ['offset' => ($openTag->pos ?? 0) + strlen('<?php'), 'prefix' => "\n\n"];

        return new FileScope(
            $namespace,
            $imports,
            $classImports,
            $namespaceAnchor ?? $declareAnchor ?? $openTagAnchor,
        );
    }
}
