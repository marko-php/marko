<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use PhpToken;

readonly class ClassReference
{
    /** A name after one of these is a member, a function or a constant: it cannot hide a class. */
    private const array NOT_A_CLASS_NAME_AFTER = [
        T_OBJECT_OPERATOR,
        T_NULLSAFE_OBJECT_OPERATOR,
        T_DOUBLE_COLON,
        T_FUNCTION,
        T_CONST,
    ];

    public function __construct(
        private FileScopeReader $scopeReader = new FileScopeReader(),
    ) {}

    /**
     * What to insert for each class so that the code stays valid, and the edits that make it so.
     * The document is read once, whatever the number of classes.
     *
     * @param list<string> $classes Full class names without a leading backslash
     * @param int $start Byte offset where the replaced text starts
     * @param int $end Byte offset where the replaced text ends
     * @return array<string, array{newText: string, additionalTextEdits: list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, newText: string}>}>
     */
    public function forClasses(
        array $classes,
        string $text,
        int $start,
        int $end,
    ): array {
        $scope = $this->scopeReader->read($text, $start);
        $positions = new DocumentPositions($text);
        $usedNames = $this->usedNames($text, $start, $end);
        $decisions = [];

        foreach ($classes as $class) {
            $decisions[$class] = $this->forClass($class, $scope, $positions, $usedNames);
        }

        return $decisions;
    }

    /**
     * @param array<string, true> $usedNames
     * @return array{newText: string, additionalTextEdits: list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, newText: string}>}
     */
    private function forClass(
        string $class,
        FileScope $scope,
        DocumentPositions $positions,
        array $usedNames,
    ): array {
        $alias = array_find_key(
            $scope->imports,
            fn (string $imported): bool => strcasecmp($imported, $class) === 0,
        );

        $short = $this->shortName($class);
        $takenByImport = array_any(
            array_keys($scope->imports),
            fn (string $name): bool => strcasecmp($name, $short) === 0,
        );
        $inScopeNamespace = strcasecmp($this->namespaceOf($class), $scope->namespace) === 0;
        $edits = [];

        if ($alias !== null) {
            $reference = $alias;
        } elseif (
            $inScopeNamespace
            && !$takenByImport
        ) {
            $reference = $short;
        } elseif (
            !$takenByImport
            && !isset($usedNames[strtolower($short)])
        ) {
            $reference = $short;
            $edits[] = $this->importEdit($class, $scope, $positions);
        } else {
            $reference = '\\' . $class;
        }

        return [
            'newText' => $reference . '::class',
            'additionalTextEdits' => $edits,
        ];
    }

    /**
     * The names written in the document as an unqualified name or as the first part of a qualified one,
     * lowercased. The replaced range is the user's half typed word, so it does not count.
     *
     * @return array<string, true>
     */
    private function usedNames(
        string $text,
        int $start,
        int $end,
    ): array {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($text),
            fn (PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $names = [];

        foreach ($tokens as $index => $token) {
            if (
                in_array($token->id, [T_STRING, T_NAME_QUALIFIED], true)
                && (
                    $token->pos < $start
                    || $token->pos >= $end
                )
                && !in_array($tokens[$index - 1]->id ?? null, self::NOT_A_CLASS_NAME_AFTER, true)
            ) {
                $names[strtolower(explode('\\', $token->text, 2)[0])] = true;
            }
        }

        return $names;
    }

    /**
     * @return array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, newText: string}
     */
    private function importEdit(
        string $class,
        FileScope $scope,
        DocumentPositions $positions,
    ): array {
        $statement = 'use ' . $class . ';';
        $following = array_find(
            $scope->classImports,
            fn (array $import): bool => strcasecmp($import['class'], $class) > 0,
        );
        $last = array_last($scope->classImports);
        $edit = match (true) {
            $following !== null => [$following['start'], $statement . "\n"],
            $last !== null => [$last['end'], "\n" . $statement],
            default => [$scope->firstImport['offset'], $scope->firstImport['prefix'] . $statement],
        };
        $position = $positions->positionAt($edit[0]);

        return [
            'range' => ['start' => $position, 'end' => $position],
            'newText' => $edit[1],
        ];
    }

    private function shortName(
        string $class,
    ): string {
        return array_last(explode('\\', $class));
    }

    private function namespaceOf(
        string $class,
    ): string {
        return substr($class, 0, max(0, strlen($class) - strlen($this->shortName($class)) - 1));
    }
}
