<?php

declare(strict_types=1);

namespace Marko\Tests\Support\DocsClassReference;

use CompileError;
use PhpToken;
use RuntimeException;

require_once __DIR__ . '/DocsClassReferenceScanner.php';
require_once __DIR__ . '/MarkdownPhpBlocks.php';

/**
 * Finds fenced PHP examples in Markdown that are a whole file but cannot be
 * pasted into one as they are.
 *
 * A whole file declares a class, interface, enum, or trait at the top level, or
 * has a `title=` on its fence and returns an array, or has an opening tag of its
 * own. Anything else, including code that does not parse, is a piece of a file.
 */
class DocsWholeExampleScanner
{
    /**
     * The pages under the docs-markdown docs tree. Package READMEs are not checked.
     *
     * @return list<string>
     */
    public static function discoverDocsPages(
        string $packagesRoot,
    ): array {
        return array_values(array_filter(
            DocsClassReferenceScanner::discoverMarkdownFiles($packagesRoot),
            fn (string $file): bool => str_starts_with($file, $packagesRoot . '/docs-markdown/docs/'),
        ));
    }

    /**
     * @param list<string> $files
     * @return list<array{file: string, line: int, problem: string}>
     * @throws RuntimeException
     */
    public function findProblems(
        array $files,
    ): array {
        $problems = [];

        foreach ($files as $file) {
            foreach (MarkdownPhpBlocks::read($file) as $block) {
                foreach ($this->problemsIn($block['info'], implode("\n", $block['code'])) as $problem) {
                    $problems[] = ['file' => $file, 'line' => $block['line'], 'problem' => $problem];
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function problemsIn(
        string $info,
        string $code,
    ): array {
        // An indented fence leaves its indentation in front of the first line.
        $code = ltrim($code);
        $startsWithTag = str_starts_with($code, '<?php');
        $parsed = $this->parse($code);

        if ($parsed === null) {
            return [];
        }

        ['tokens' => $tokens, 'hasOwnTag' => $hasOwnTag] = $parsed;
        $declaresClass = $this->declaresClass($tokens);
        $isTitledArrayFile = preg_match('/\btitle=/', $info) === 1
            && $this->returnsArray($tokens);

        if (
            !$declaresClass
            && !$isTitledArrayFile
            && !$hasOwnTag
        ) {
            return [];
        }

        $problems = [];

        if (!$startsWithTag) {
            $problems[] = 'does not start with `<?php`';
        }

        if (!$this->declaresStrictTypes($tokens)) {
            $problems[] = 'has no `declare(strict_types=1);`';
        }

        if (
            $declaresClass
            && !$this->contains($tokens, T_NAMESPACE)
        ) {
            $problems[] = 'has no namespace';
        }

        return $problems;
    }

    /**
     * Parse the example as a PHP file, adding the opening tag when it has none.
     *
     * @return array{tokens: list<PhpToken>, hasOwnTag: bool}|null null when it does not parse
     */
    private function parse(
        string $code,
    ): ?array {
        if (!str_starts_with($code, '<?php')) {
            try {
                return ['tokens' => $this->significantTokens("<?php\n" . $code), 'hasOwnTag' => false];
            } catch (CompileError) {
                // A piece of a file, or a file with something above its opening tag.
            }
        }

        try {
            $tokens = $this->significantTokens($code);
        } catch (CompileError) {
            return null;
        }

        return ['tokens' => $tokens, 'hasOwnTag' => $this->contains($tokens, T_OPEN_TAG)];
    }

    /**
     * The tokens of the code, without whitespace and comments.
     *
     * @return list<PhpToken>
     * @throws CompileError
     */
    private function significantTokens(
        string $code,
    ): array {
        return array_values(array_filter(
            PhpToken::tokenize($code, TOKEN_PARSE),
            fn (PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
    }

    /**
     * Whether a named class, interface, enum, or trait is declared at the top level.
     *
     * @param list<PhpToken> $tokens
     */
    private function declaresClass(
        array $tokens,
    ): bool {
        // Only a declaration is followed by a name: an anonymous class is not.
        return array_any(
            $this->topLevelTokens($tokens),
            fn (PhpToken $token, int $index): bool => $token->is([T_CLASS, T_INTERFACE, T_ENUM, T_TRAIT])
                && $tokens[$index + 1]->is(T_STRING),
        );
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function returnsArray(
        array $tokens,
    ): bool {
        return array_any(
            $this->topLevelTokens($tokens),
            fn (PhpToken $token, int $index): bool => $token->is(T_RETURN)
                && $tokens[$index + 1]->is(['[', T_ARRAY]),
        );
    }

    /**
     * The tokens outside every pair of braces, keyed by their position.
     *
     * @param list<PhpToken> $tokens
     * @return array<int, PhpToken>
     */
    private function topLevelTokens(
        array $tokens,
    ): array {
        $topLevel = [];
        $depth = 0;

        foreach ($tokens as $index => $token) {
            // The braces inside strings open with their own tokens and close with a plain `}`.
            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is('}')) {
                $depth--;
            } elseif ($depth === 0) {
                $topLevel[$index] = $token;
            }
        }

        return $topLevel;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function declaresStrictTypes(
        array $tokens,
    ): bool {
        return str_contains(
            implode('', array_map(fn (PhpToken $token): string => $token->text, $tokens)),
            'declare(strict_types=1)',
        );
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private function contains(
        array $tokens,
        int $kind,
    ): bool {
        return array_any($tokens, fn (PhpToken $token): bool => $token->is($kind));
    }
}
