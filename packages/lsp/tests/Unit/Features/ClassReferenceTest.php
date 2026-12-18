<?php

declare(strict_types=1);

use Marko\Lsp\Features\ClassReference;
use Marko\Lsp\Features\DocumentPositions;
use Marko\Lsp\Features\FileScopeReader;

/**
 * Applies what ClassReference decides to a document and returns the whole source. The word
 * the completion replaces sits between `<|` and `|>`. The result is also parsed, so a
 * ParseError fails the test.
 *
 * @param array{newText: string, additionalTextEdits: list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, newText: string}>}|null $decision filled with what was decided
 */
function classReferenceApplied(
    string $marked,
    string $class,
    ?array &$decision = null,
): string {
    $start = strpos($marked, '<|');
    $end = strpos($marked, '|>');
    $text = substr($marked, 0, $start)
        . substr($marked, $start + 2, $end - $start - 2)
        . substr($marked, $end + 2);
    $end -= 2;

    $decision = new ClassReference()->forClasses([$class], $text, $start, $end)[$class];
    $positions = new DocumentPositions($text);
    $edits = [
        [$start, $end, $decision['newText']],
        ...array_map(
            fn (array $edit): array => [
                $positions->offsetAt($edit['range']['start']['line'], $edit['range']['start']['character']),
                $positions->offsetAt($edit['range']['end']['line'], $edit['range']['end']['character']),
                $edit['newText'],
            ],
            $decision['additionalTextEdits'],
        ),
    ];
    usort($edits, fn (array $first, array $second): int => $second[0] <=> $first[0]);

    foreach ($edits as [$from, $to, $newText]) {
        $text = substr($text, 0, $from) . $newText . substr($text, $to);
    }

    PhpToken::tokenize($text, TOKEN_PARSE);

    return $text;
}

it('inserts the alias of a class that is already imported, also from a group or with as', function (): void {
    $cases = [
        'plain import' => [
            "<?php\n\nuse App\\Http\\AuthMiddleware;\n\n#[Middleware(<|Au|>)]\nclass A {}\n",
            'App\Http\AuthMiddleware',
            "<?php\n\nuse App\\Http\\AuthMiddleware;\n\n#[Middleware(AuthMiddleware::class)]\nclass A {}\n",
        ],
        'import with as' => [
            "<?php\n\nuse App\\Http\\AuthMiddleware as Gate;\n\n#[Middleware(<|Ga|>)]\nclass A {}\n",
            'App\Http\AuthMiddleware',
            "<?php\n\nuse App\\Http\\AuthMiddleware as Gate;\n\n#[Middleware(Gate::class)]\nclass A {}\n",
        ],
        'group import' => [
            "<?php\n\nuse App\\Http\\{Other, AuthMiddleware};\n\n#[Middleware(<|Au|>)]\nclass A {}\n",
            'App\Http\AuthMiddleware',
            "<?php\n\nuse App\\Http\\{Other, AuthMiddleware};\n\n#[Middleware(AuthMiddleware::class)]\nclass A {}\n",
        ],
        'group import with as' => [
            "<?php\n\nuse App\\Http\\{Other, AuthMiddleware as Gate};\n\n#[Middleware(<|Ga|>)]\nclass A {}\n",
            'App\Http\AuthMiddleware',
            "<?php\n\nuse App\\Http\\{Other, AuthMiddleware as Gate};\n\n#[Middleware(Gate::class)]\nclass A {}\n",
        ],
    ];

    foreach ($cases as $name => [$marked, $class, $expected]) {
        $result = classReferenceApplied($marked, $class, $decision);

        expect($result)->toBe($expected, $name)
            ->and($decision['additionalTextEdits'])->toBeEmpty($name);
    }
});

it('inserts the short name of a class in the same namespace', function (): void {
    $cases = [
        'same namespace' => [
            "<?php\n\nnamespace App\\Http;\n\nuse Other\\Thing;\n\n#[Middleware(<|Au|>)]\nclass A {}\n",
            'App\Http\AuthMiddleware',
            "<?php\n\nnamespace App\\Http;\n\nuse Other\\Thing;\n\n#[Middleware(AuthMiddleware::class)]\nclass A {}\n",
        ],
        'both global' => [
            "<?php\n\n#[Middleware(<|Au|>)]\nclass A {}\n",
            'AuthMiddleware',
            "<?php\n\n#[Middleware(AuthMiddleware::class)]\nclass A {}\n",
        ],
        'namespace written in another case' => [
            "<?php\n\nnamespace app\\http;\n\n#[Middleware(<|Au|>)]\nclass A {}\n",
            'App\Http\AuthMiddleware',
            "<?php\n\nnamespace app\\http;\n\n#[Middleware(AuthMiddleware::class)]\nclass A {}\n",
        ],
    ];

    foreach ($cases as $name => [$marked, $class, $expected]) {
        $result = classReferenceApplied($marked, $class, $decision);

        expect($result)->toBe($expected, $name)
            ->and($decision['additionalTextEdits'])->toBeEmpty($name);
    }
});

it('adds the import in alphabetical order', function (): void {
    $attribute = "#[Middleware(<|Au|>)]\nclass B {}\n";
    $cases = [
        'before the first import' => [
            "<?php\n\nnamespace App;\n\nuse Lib\\Beta;\nuse Lib\\Delta;\n\n" . $attribute,
            'Lib\Alpha',
            "<?php\n\nnamespace App;\n\nuse Lib\\Alpha;\nuse Lib\\Beta;\nuse Lib\\Delta;\n\n"
                . "#[Middleware(Alpha::class)]\nclass B {}\n",
        ],
        'between two imports, whatever their case' => [
            "<?php\n\nnamespace App;\n\nuse Lib\\beta;\nuse Lib\\Delta;\n\n" . $attribute,
            'Lib\Charlie',
            "<?php\n\nnamespace App;\n\nuse Lib\\beta;\nuse Lib\\Charlie;\nuse Lib\\Delta;\n\n"
                . "#[Middleware(Charlie::class)]\nclass B {}\n",
        ],
        'after the last import' => [
            "<?php\n\nnamespace App;\n\nuse Lib\\Beta;\nuse Lib\\Delta;\n\n" . $attribute,
            'Lib\Zulu',
            "<?php\n\nnamespace App;\n\nuse Lib\\Beta;\nuse Lib\\Delta;\nuse Lib\\Zulu;\n\n"
                . "#[Middleware(Zulu::class)]\nclass B {}\n",
        ],
        'a group sorts by its first class' => [
            "<?php\n\nnamespace App;\n\nuse Lib\\{Beta, Zeta};\nuse Lib\\Delta;\n\n" . $attribute,
            'Lib\Charlie',
            "<?php\n\nnamespace App;\n\nuse Lib\\{Beta, Zeta};\nuse Lib\\Charlie;\nuse Lib\\Delta;\n\n"
                . "#[Middleware(Charlie::class)]\nclass B {}\n",
        ],
        'use function and use const are not class imports' => [
            "<?php\n\nnamespace App;\n\nuse Lib\\Beta;\nuse function Lib\\zzz;\nuse const Lib\\ZZZ;\n\n" . $attribute,
            'Lib\Zulu',
            "<?php\n\nnamespace App;\n\nuse Lib\\Beta;\nuse Lib\\Zulu;\nuse function Lib\\zzz;\nuse const Lib\\ZZZ;\n\n"
                . "#[Middleware(Zulu::class)]\nclass B {}\n",
        ],
        'a trait use and a closure use are not imports' => [
            "<?php\n\nnamespace App;\n\nuse Lib\\Beta;\n\nclass A\n{\n    use Zebra;\n}\n\n"
                . "\$callback = function () use (\$name): void {};\n\n" . $attribute,
            'Lib\Zulu',
            "<?php\n\nnamespace App;\n\nuse Lib\\Beta;\nuse Lib\\Zulu;\n\nclass A\n{\n    use Zebra;\n}\n\n"
                . "\$callback = function () use (\$name): void {};\n\n#[Middleware(Zulu::class)]\nclass B {}\n",
        ],
    ];

    foreach ($cases as $name => [$marked, $class, $expected]) {
        expect(classReferenceApplied($marked, $class))->toBe($expected, $name);
    }
});

it('adds the first import after the namespace, the declare statement or the open tag', function (): void {
    $cases = [
        'after the namespace' => [
            "<?php\n\nnamespace App;\n\n#[Middleware(<|Au|>)]\nclass B {}\n",
            "<?php\n\nnamespace App;\n\nuse Lib\\Zulu;\n\n#[Middleware(Zulu::class)]\nclass B {}\n",
        ],
        'after the namespace that follows a declare' => [
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App;\n\n#[Middleware(<|Au|>)]\nclass B {}\n",
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace App;\n\nuse Lib\\Zulu;\n\n"
                . "#[Middleware(Zulu::class)]\nclass B {}\n",
        ],
        'after the declare statement' => [
            "<?php\n\ndeclare(strict_types=1);\n\n#[Middleware(<|Au|>)]\nclass B {}\n",
            "<?php\n\ndeclare(strict_types=1);\n\nuse Lib\\Zulu;\n\n#[Middleware(Zulu::class)]\nclass B {}\n",
        ],
        'after the open tag' => [
            "<?php\n\n#[Middleware(<|Au|>)]\nclass B {}\n",
            "<?php\n\nuse Lib\\Zulu;\n\n#[Middleware(Zulu::class)]\nclass B {}\n",
        ],
        'after the open tag, with a space behind it' => [
            "<?php #[Middleware(<|Au|>)]\nclass B {}\n",
            "<?php\n\nuse Lib\\Zulu; #[Middleware(Zulu::class)]\nclass B {}\n",
        ],
        'after the brace of a bracketed namespace' => [
            "<?php\n\nnamespace App {\n    #[Middleware(<|Au|>)]\n    class B {}\n}\n",
            "<?php\n\nnamespace App {\nuse Lib\\Zulu;\n    #[Middleware(Zulu::class)]\n    class B {}\n}\n",
        ],
        'after the brace of the global bracketed namespace' => [
            "<?php\n\nnamespace {\n    #[Middleware(<|Au|>)]\n    class B {}\n}\n",
            "<?php\n\nnamespace {\nuse Lib\\Zulu;\n    #[Middleware(Zulu::class)]\n    class B {}\n}\n",
        ],
        'after an import of a bracketed namespace' => [
            "<?php\n\nnamespace App {\n    use Lib\\Beta;\n\n    #[Middleware(<|Au|>)]\n    class B {}\n}\n",
            "<?php\n\nnamespace App {\n    use Lib\\Beta;\nuse Lib\\Zulu;\n\n"
                . "    #[Middleware(Zulu::class)]\n    class B {}\n}\n",
        ],
        'the imports of an earlier bracketed namespace do not count' => [
            "<?php\n\nnamespace One {\n    use Lib\\Zulu;\n}\n\nnamespace Two {\n    #[Middleware(<|Au|>)]\n    class B {}\n}\n",
            "<?php\n\nnamespace One {\n    use Lib\\Zulu;\n}\n\nnamespace Two {\nuse Lib\\Zulu;\n"
                . "    #[Middleware(Zulu::class)]\n    class B {}\n}\n",
        ],
    ];

    foreach ($cases as $name => [$marked, $expected]) {
        expect(classReferenceApplied($marked, 'Lib\Zulu'))->toBe($expected, $name);
    }
});

it('inserts the full name when the short name already means something else in the file', function (): void {
    $head = "<?php\n\nnamespace App;\n\n";
    $attribute = "#[Middleware(<|Au|>)]\nclass B {}\n";
    $cases = [
        'another import has the name' => [
            $head . "use Other\\AuthMiddleware;\n\n" . $attribute,
            'Lib\AuthMiddleware',
        ],
        'another import has the name in another case' => [
            $head . "use Other\\authmiddleware;\n\n" . $attribute,
            'Lib\AuthMiddleware',
        ],
        'another import has the name of a class in the own namespace' => [
            $head . "use Other\\AuthMiddleware;\n\n" . $attribute,
            'App\AuthMiddleware',
        ],
        'a class declared in the file' => [
            $head . "class AuthMiddleware {}\n\n" . $attribute,
            'Lib\AuthMiddleware',
        ],
        'the name used before the cursor' => [
            $head . "\$first = new AuthMiddleware();\n\n" . $attribute,
            'Lib\AuthMiddleware',
        ],
        'the name used after the cursor, in another case' => [
            $head . $attribute . "\n\$last = new authmiddleware();\n",
            'Lib\AuthMiddleware',
        ],
        'the name as the first part of a qualified name' => [
            $head . "AuthMiddleware\\Sub::run();\n\n" . $attribute,
            'Lib\AuthMiddleware',
        ],
    ];

    foreach ($cases as $name => [$marked, $class]) {
        $result = classReferenceApplied($marked, $class, $decision);

        expect($result)->toBe(preg_replace('/<\|.*?\|>/', '\\\\' . $class . '::class', $marked), $name)
            ->and($decision['additionalTextEdits'])->toBeEmpty($name);
    }

    $imported = [
        'the half typed word is the whole name' => "#[Middleware(<|AuthMiddleware|>)]\nclass B {}\n",
        'names after an arrow, a nullsafe arrow, a double colon, function and const' => "\$a->AuthMiddleware();\n"
            . "\$b?->AuthMiddleware;\nUnrelated::AuthMiddleware;\nfunction AuthMiddleware() {}\nconst AuthMiddleware = 1;\n\n"
            . $attribute,
    ];

    foreach ($imported as $name => $body) {
        $result = classReferenceApplied($head . $body, 'Lib\AuthMiddleware');

        expect($result)
            ->toStartWith($head . "use Lib\\AuthMiddleware;\n\n", $name)
            ->toContain('(AuthMiddleware::class)');
    }
});

it('reads imports after a string that interpolates with a dollar and a brace', function (): void {
    $text = "<?php\n\nnamespace App;\n\nclass A\n{\n    use Helper;\n\n    public function greet(string \$name): string\n    {\n        return \"\${name}\";\n    }\n\n    use Other;\n}\n\n#[Middleware()]\nclass B {}\n";
    $scope = new FileScopeReader()->read($text, strlen($text));

    expect($scope->imports)->toBeEmpty()
        ->and($scope->classImports)->toBeEmpty();
});

it('skips an unfinished use statement', function (): void {
    $text = "<?php\n\nnamespace App;\n\nuse ;\nuse Lib\\Other;\n\n#[Middleware(Au)]\nclass A {}\n";
    $start = strpos($text, 'Au)');
    $scope = new FileScopeReader()->read($text, $start);
    $decision = new ClassReference()->forClasses(
        ['Lib\AuthMiddleware'],
        $text,
        $start,
        $start + 2,
    )['Lib\AuthMiddleware'];

    expect(array_column($scope->classImports, 'class'))->toBe(['Lib\Other'])
        ->and($decision['newText'])->toBe('AuthMiddleware::class');
});

it('reads the document once for a whole completion', function (): void {
    $text = "<?php\n\nnamespace App;\n\nuse Lib\\Imported;\n\n\$taken = new Taken();\n#[Middleware(Mi)]\nclass A {}\n";
    $start = strpos($text, 'Mi)');
    $classes = ['Lib\Imported', 'App\Local', 'Lib\Fresh', 'Other\Taken'];

    $decisions = new ClassReference()->forClasses($classes, $text, $start, $start + 2);

    expect(array_keys($decisions))->toBe($classes)
        ->and($decisions['Lib\Imported']['newText'])->toBe('Imported::class')
        ->and($decisions['App\Local']['newText'])->toBe('Local::class')
        ->and($decisions['Lib\Fresh']['newText'])->toBe('Fresh::class')
        ->and($decisions['Lib\Fresh']['additionalTextEdits'])->toHaveCount(1)
        ->and($decisions['Other\Taken']['newText'])->toBe('\Other\Taken::class')
        ->and($decisions['Other\Taken']['additionalTextEdits'])->toBeEmpty();
});
