<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use PhpToken;

/**
 * Finds the attribute argument at a cursor from PHP's own tokens of the text before it.
 *
 * @phpstan-type Bracket array{kind: string, open: int, argumentStart: int, commas: int}
 * @phpstan-type OpenString array{quote: string, partial: string, index: int, tokens: int}
 * @phpstan-type Target array{parent: Bracket, inArray: bool, name: ?string, valueStart: int}
 */
readonly class AttributeArgumentReader
{
    private const string NAME_PATTERN = '/^\\\\?(?:[A-Za-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*\\\\?)?$/';

    private const string CLASS_SUFFIX_PATTERN = '/^(?:::(?:[A-Za-z_\x80-\xff][\w\x80-\xff]*)?)?/';

    private const string NAME_REST_PATTERN = '/^[\w\\\\\x80-\xff]*(?:::(?:[A-Za-z_\x80-\xff][\w\x80-\xff]*)?)?/';

    private const string STRING_REST_PATTERN = '/^[^\s\'"\/,()\[\]]*/';

    private const string NAME_START_PATTERN = '/^[\w\\\\\x80-\xff]/';

    /**
     * Marko's own attributes the features know, by short name.
     */
    public const array ATTRIBUTES = [
        'Observer' => 'Marko\Core\Attributes\Observer',
        'Plugin' => 'Marko\Core\Attributes\Plugin',
        'Middleware' => 'Marko\Routing\Attributes\Middleware',
        'Get' => 'Marko\Routing\Attributes\Get',
        'Post' => 'Marko\Routing\Attributes\Post',
        'Put' => 'Marko\Routing\Attributes\Put',
        'Patch' => 'Marko\Routing\Attributes\Patch',
        'Delete' => 'Marko\Routing\Attributes\Delete',
        'Head' => 'Marko\Routing\Attributes\Head',
        'Options' => 'Marko\Routing\Attributes\Options',
    ];

    public function __construct(
        private FileScopeReader $fileScopeReader = new FileScopeReader(),
        private PhpImports $phpImports = new PhpImports(),
    ) {}

    public function read(
        string $text,
        int $offset,
    ): ?AttributeArgument {
        $prefix = substr($text, 0, $offset);

        if (!str_contains($prefix, '#[')) {
            return null;
        }

        $raw = PhpToken::tokenize($prefix);

        if ($this->endsInOpenComment(array_last($raw))) {
            return null;
        }

        $tokens = array_values(array_filter(
            $raw,
            fn (PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $stack = $this->bracketStack($tokens);
        $string = $this->openString($tokens, $stack);

        if (($string['quote'] ?? null) === '"') {
            array_pop($stack);
        }

        $target = $this->targetOf($tokens, $stack);

        if ($target === null) {
            return null;
        }

        $value = $string === null
            ? $this->nameValue($tokens, $target['valueStart'], $text, $offset)
            : $this->stringValue($string, $target['valueStart'], $text, $offset);
        $attribute = $value === null
            ? null
            : $this->resolveAttribute($tokens[$target['parent']['open'] - 1], $text, $offset);

        if ($attribute === null) {
            return null;
        }

        return new AttributeArgument(
            $attribute,
            $target['parent']['commas'],
            $target['name'],
            $target['inArray'],
            $string['quote'] ?? null,
            $value['partial'],
            $offset - strlen($value['partial']),
            $value['end'],
        );
    }

    /**
     * The brackets still open at the end of the tokens. An open `"` and a heredoc count as brackets.
     *
     * @param list<PhpToken> $tokens
     * @return list<Bracket>
     */
    private function bracketStack(
        array $tokens,
    ): array {
        $stack = [];

        foreach ($tokens as $index => $token) {
            if ($token->text === '"') {
                if ((array_last($stack)['kind'] ?? null) === '"') {
                    array_pop($stack);
                } else {
                    $stack[] = ['kind' => '"', 'open' => $index, 'argumentStart' => $index + 1, 'commas' => 0];
                }
            } elseif (
                $token->id === T_ATTRIBUTE
                || $token->text === '('
                || $token->text === '['
                || $token->text === '{'
                || $token->id === T_CURLY_OPEN
                || $token->id === T_DOLLAR_OPEN_CURLY_BRACES
                || $token->id === T_START_HEREDOC
            ) {
                $stack[] = ['kind' => $token->text, 'open' => $index, 'argumentStart' => $index + 1, 'commas' => 0];
            } elseif (
                $token->text === ']'
                || $token->text === ')'
                || $token->text === '}'
                || $token->id === T_END_HEREDOC
            ) {
                array_pop($stack);
            } elseif (
                $token->text === ','
                && $stack !== []
            ) {
                $stack[array_key_last($stack)]['argumentStart'] = $index + 1;
                $stack[array_key_last($stack)]['commas']++;
            }
        }

        return $stack;
    }

    /**
     * The string that is open at the cursor: a `'` string is one token, a `"` string is the open
     * `"` on the stack followed by at most one token of its contents.
     *
     * @param list<PhpToken> $tokens
     * @param list<Bracket> $stack
     * @return ?OpenString
     */
    private function openString(
        array $tokens,
        array $stack,
    ): ?array {
        $last = array_last($tokens);

        if ((array_last($stack)['kind'] ?? null) === '"') {
            $quoteIndex = array_last($stack)['open'];

            return [
                'quote' => '"',
                'partial' => $tokens[$quoteIndex + 1]->text ?? '',
                'index' => $quoteIndex,
                'tokens' => count($tokens) - $quoteIndex - 1,
            ];
        }

        if (
            $last?->id === T_ENCAPSED_AND_WHITESPACE
            && str_starts_with($last->text, "'")
        ) {
            return [
                'quote' => "'",
                'partial' => substr($last->text, 1),
                'index' => array_key_last($tokens),
                'tokens' => 0,
            ];
        }

        return null;
    }

    /**
     * The attribute's `(` the cursor is directly in (or in the argument's own array), the name of
     * the argument and the token its value starts at.
     *
     * @param list<PhpToken> $tokens
     * @param list<Bracket> $stack
     * @return ?Target
     */
    private function targetOf(
        array $tokens,
        array $stack,
    ): ?array {
        $top = array_last($stack);

        if ($top === null) {
            return null;
        }

        $inArray = $top['kind'] === '[';
        $parentKey = $inArray
            ? array_key_last($stack) - 1
            : array_key_last($stack);
        $parent = $stack[$parentKey] ?? null;
        $before = $tokens[($parent['open'] ?? 0) - 2] ?? null;

        if (
            ($parent['kind'] ?? null) !== '('
            || ($stack[$parentKey - 1]['kind'] ?? null) !== '#['
            || (
                $before?->id !== T_ATTRIBUTE
                && $before?->text !== ','
            )
        ) {
            return null;
        }

        $argumentStart = $parent['argumentStart'];
        $name = null;

        if (($tokens[$argumentStart + 1]->text ?? null) === ':') {
            $name = $tokens[$argumentStart]->text;
            $argumentStart += 2;
        }

        if (
            $inArray
            && $top['open'] !== $argumentStart
        ) {
            return null;
        }

        return [
            'parent' => $parent,
            'inArray' => $inArray,
            'name' => $name,
            'valueStart' => $inArray
                ? $top['argumentStart']
                : $argumentStart,
        ];
    }

    /**
     * @param list<PhpToken> $tokens
     * @return ?array{partial: string, end: int}
     */
    private function nameValue(
        array $tokens,
        int $valueStart,
        string $text,
        int $offset,
    ): ?array {
        $value = array_slice($tokens, $valueStart);
        $partial = implode('', array_map(
            fn (PhpToken $token): string => $token->text,
            $value,
        ));
        $rest = substr($text, $offset);

        if (
            preg_match(self::NAME_PATTERN, $partial) !== 1
            || !$this->isUnbroken($value, $offset)
            || (
                $partial === ''
                && preg_match(self::NAME_START_PATTERN, $rest) === 1
            )
        ) {
            return null;
        }

        return [
            'partial' => $partial,
            'end' => $offset + $this->lengthOfMatch(
                $partial === ''
                    ? self::CLASS_SUFFIX_PATTERN
                    : self::NAME_REST_PATTERN,
                $rest,
            ),
        ];
    }

    /**
     * @param OpenString $string
     * @return ?array{partial: string, end: int}
     */
    private function stringValue(
        array $string,
        int $valueStart,
        string $text,
        int $offset,
    ): ?array {
        if (
            $string['index'] !== $valueStart
            || $string['tokens'] > 1
            || str_contains($string['partial'], "\n")
        ) {
            return null;
        }

        return [
            'partial' => $string['partial'],
            'end' => $offset + $this->lengthOfMatch(self::STRING_REST_PATTERN, substr($text, $offset)),
        ];
    }

    private function lengthOfMatch(
        string $pattern,
        string $subject,
    ): int {
        preg_match($pattern, $subject, $match);

        return strlen($match[0]);
    }

    /**
     * The tokens of a value must touch each other and end exactly at the cursor.
     *
     * @param list<PhpToken> $value
     */
    private function isUnbroken(
        array $value,
        int $offset,
    ): bool {
        $end = $offset;

        foreach (array_reverse($value) as $token) {
            if ($token->pos + strlen($token->text) !== $end) {
                return false;
            }

            $end = $token->pos;
        }

        return true;
    }

    /**
     * A `//` or `#` comment that ends at the cursor is always open; a `/*` comment is open
     * until its `*` `/` is typed.
     */
    private function endsInOpenComment(
        ?PhpToken $last,
    ): bool {
        if (
            $last === null
            || !in_array($last->id, [T_COMMENT, T_DOC_COMMENT], true)
        ) {
            return false;
        }

        return !str_starts_with($last->text, '/*')
            || strlen($last->text) < 4
            || !str_ends_with($last->text, '*/');
    }

    /**
     * An import decides; a short name without an import is accepted for Marko's own attributes,
     * because the import may not be written yet.
     */
    private function resolveAttribute(
        PhpToken $name,
        string $text,
        int $offset,
    ): ?string {
        $scope = $this->fileScopeReader->read($text, $offset);
        $isImported = array_key_exists(
            strtolower($name->text),
            array_change_key_case($scope->imports),
        );

        if (
            $name->id === T_STRING
            && !$isImported
        ) {
            return array_change_key_case(self::ATTRIBUTES)[strtolower($name->text)] ?? null;
        }

        $resolved = $this->phpImports->resolve($name, $scope->namespace, $scope->imports);

        return array_find(
            self::ATTRIBUTES,
            fn (string $class): bool => strcasecmp($class, $resolved) === 0,
        );
    }
}
