<?php

declare(strict_types=1);

use Marko\Lsp\Features\AttributeArgument;
use Marko\Lsp\Features\AttributeArgumentReader;

const READER_MIDDLEWARE = 'Marko\Routing\Attributes\Middleware';

/**
 * Reads the argument at the `§` of a document; the `§` itself is not part of the text.
 */
function argumentReadAtMarker(
    string $marked,
): ?AttributeArgument {
    $offset = strpos($marked, '§');

    return new AttributeArgumentReader()->read(
        substr($marked, 0, $offset) . substr($marked, $offset + strlen('§')),
        $offset,
    );
}

it('reads a positional argument that is empty, a partial name or a qualified name', function (
    string $marked,
    string $partial,
): void {
    $offset = strpos($marked, '§');

    expect(argumentReadAtMarker($marked))->toEqual(new AttributeArgument(
        READER_MIDDLEWARE,
        0,
        null,
        false,
        null,
        $partial,
        $offset - strlen($partial),
        $offset,
    ));
})->with([
    'empty' => ["<?php\n#[Middleware(§", ''],
    'partial name' => ["<?php\n#[Middleware(Au§", 'Au'],
    'qualified name' => ["<?php\n#[Middleware(App\\Au§", 'App\\Au'],
    'fully qualified name with trailing backslash' => ["<?php\n#[Middleware(\\App\\§", '\\App\\'],
    'keyword Use' => ["<?php\n#[Middleware(Use§", 'Use'],
    'keyword For' => ["<?php\n#[Middleware(For§", 'For'],
]);

it('reads a named argument', function (): void {
    $marked = "<?php\n#[Middleware(middleware: Au§";
    $offset = strpos($marked, '§');

    expect(argumentReadAtMarker($marked))->toEqual(new AttributeArgument(
        READER_MIDDLEWARE,
        0,
        'middleware',
        false,
        null,
        'Au',
        $offset - 2,
        $offset,
    ));
});

it('reads an element of an array, also over several lines and after other elements', function (
    string $marked,
    string $partial,
    ?string $name,
): void {
    $offset = strpos($marked, '§');

    expect(argumentReadAtMarker($marked))->toEqual(new AttributeArgument(
        READER_MIDDLEWARE,
        0,
        $name,
        true,
        null,
        $partial,
        $offset - strlen($partial),
        $offset,
    ));
})->with([
    'first element' => ["<?php\n#[Middleware([§", '', null],
    'partial name' => ["<?php\n#[Middleware([Au§", 'Au', null],
    'named argument' => ["<?php\n#[Middleware(middleware: [Au§", 'Au', 'middleware'],
    'after other elements' => ["<?php\n#[Middleware([A::class, B::class, Au§", 'Au', null],
    'over several lines' => ["<?php\n#[Middleware([\n    A::class,\n    // note\n    Au§", 'Au', null],
]);

it('reads an open string in single and in double quotes', function (
    string $marked,
    string $quote,
    string $partial,
    bool $inArray,
    ?string $name,
): void {
    $offset = strpos($marked, '§');

    expect(argumentReadAtMarker($marked))->toEqual(new AttributeArgument(
        READER_MIDDLEWARE,
        0,
        $name,
        $inArray,
        $quote,
        $partial,
        $offset - strlen($partial),
        $offset,
    ));
})->with([
    'single quote, empty' => ["<?php\n#[Middleware('§", "'", '', false, null],
    'single quote, partial' => ["<?php\n#[Middleware('App\\Au§", "'", 'App\\Au', false, null],
    'double quote, empty' => ["<?php\n#[Middleware(\"§", '"', '', false, null],
    'double quote, partial' => ["<?php\n#[Middleware(\"App\\Au§", '"', 'App\\Au', false, null],
    'named argument' => ["<?php\n#[Middleware(middleware: 'Au§", "'", 'Au', false, 'middleware'],
    'in an array' => ["<?php\n#[Middleware(['A', \"Au§", '"', 'Au', true, null],
]);

it('finds the attribute among others in the same group and after nested brackets', function (
    string $marked,
    int $position,
): void {
    $offset = strpos($marked, '§');

    expect(argumentReadAtMarker($marked))->toEqual(new AttributeArgument(
        READER_MIDDLEWARE,
        $position,
        null,
        false,
        null,
        'Au',
        $offset - 2,
        $offset,
    ));
})->with([
    'after an attribute without arguments' => ["<?php\n#[Foo, Middleware(Au§", 0],
    'after an attribute with arguments' => ["<?php\n#[Foo(1, [2]), Middleware(Au§", 0],
    'after another attribute group' => ["<?php\n#[Foo(')]')]\n#[Middleware(Au§", 0],
    'second argument' => ["<?php\n#[Middleware(A::class, Au§", 1],
    'after an array' => ["<?php\n#[Middleware([A::class, B::class], Au§", 1],
    'after a nested array' => ["<?php\n#[Middleware(['a' => [1, 2]], Au§", 1],
    'after a call' => ["<?php\n#[Middleware(foo(1, 2), Au§", 1],
    'third argument' => ["<?php\n#[Middleware(1, [2, 3], Au§", 2],
]);

it(
    'resolves the attribute through its import, alias or full name, and ignores a class of another package with the same short name',
    function (
        string $marked,
        ?string $attribute,
    ): void {
        expect(argumentReadAtMarker($marked)?->attribute)->toBe($attribute);
    },
)->with([
    'import' => ["<?php\nuse Marko\\Routing\\Attributes\\Middleware;\n#[Middleware(§", READER_MIDDLEWARE],
    'alias' => ["<?php\nuse Marko\\Routing\\Attributes\\Middleware as Gate;\n#[Gate(§", READER_MIDDLEWARE],
    'alias in another case' => ["<?php\nuse Marko\\Routing\\Attributes\\Middleware as Gate;\n#[gate(§", READER_MIDDLEWARE],
    'group import' => ["<?php\nuse Marko\\Routing\\Attributes\\{Get, Middleware};\n#[Middleware(§", READER_MIDDLEWARE],
    'first part of a qualified name' => ["<?php\nuse Marko\\Routing\\Attributes;\n#[Attributes\\Middleware(§", READER_MIDDLEWARE],
    'fully qualified name' => ["<?php\nnamespace App;\n#[\\Marko\\Routing\\Attributes\\Middleware(§", READER_MIDDLEWARE],
    'full name written without a backslash' => ["<?php\n#[Marko\\Routing\\Attributes\\Middleware(§", READER_MIDDLEWARE],
    'comma separated imports before it' => ["<?php\nuse Other\\Thing, Marko\\Routing\\Attributes\\Middleware;\n#[Middleware(§", READER_MIDDLEWARE],
    'short name, import not written yet' => ["<?php\nnamespace App;\n#[Middleware(§", READER_MIDDLEWARE],
    'short name of a route attribute' => ["<?php\nnamespace App;\n#[Get('§", 'Marko\Routing\Attributes\Get'],
    'short name of observer' => ["<?php\n#[Observer(§", 'Marko\Core\Attributes\Observer'],
    'short name of plugin' => ["<?php\n#[Plugin(§", 'Marko\Core\Attributes\Plugin'],
    'class of another package with the same short name' => ["<?php\nuse Other\\Middleware;\n#[Middleware(§", null],
    'alias of another package that shadows a short name' => ["<?php\nuse Other\\Get as Middleware;\n#[Middleware(§", null],
    'same short name in the namespace of a qualified name' => ["<?php\nuse Other\\Attributes;\n#[Attributes\\Middleware(§", null],
    'attribute that is not in the list' => ["<?php\n#[Command(§", null],
    'fully qualified class of another package' => ["<?php\n#[\\Other\\Middleware(§", null],
]);

it('returns null outside an attribute argument', function (
    string $marked,
): void {
    expect(argumentReadAtMarker($marked))->toBeNull();
})->with([
    'line comment' => "<?php\n#[Middleware(\n    // see Au§",
    'line comment that ends with a comment closer' => "<?php\n#[Middleware(\n    // see Au */§",
    'hash comment' => "<?php\n#[Middleware(\n    # see Au§",
    'block comment' => "<?php\n#[Middleware(/* see Au§",
    'block comment that only looks closed' => "<?php\n#[Middleware(/*/§",
    'docblock' => "<?php\n#[Middleware(\n    /**\n     * see Au§",
    'a string elsewhere' => "<?php\n#[Middleware('x')]\nclass A\n{\n    public string \$name = 'Au§",
    'attribute marker in a string' => "<?php\n\$text = '#[Middleware(Au§",
    'attribute marker in a double quoted string' => "<?php\n\$text = \"#[Middleware(Au§",
    'attribute marker in a heredoc' => "<?php\n\$text = <<<TEXT\n#[Middleware(Au§",
    'a string open in a heredoc' => "<?php\n#[Middleware(<<<TEXT\n'Au§",
    'a string open in a nowdoc' => "<?php\n#[Middleware(<<<'TEXT'\n'Au§",
    'another attribute' => "<?php\n#[Other(Au§",
    'a method of that name called in a method body' => "<?php\n#[Middleware('x')]\nclass A\n{\n    public function f(): void\n    {\n        \$this->get(Au§",
    'a class of that name created in a method body' => "<?php\n#[Middleware('x')]\nclass A\n{\n    public function f(): void\n    {\n        new Get(Au§",
    'a call inside the attribute' => "<?php\n#[Middleware(get(Au§",
    'a static call named like the attribute in a group' => "<?php\n#[Foo, Bar::Middleware(Au§",
    'a call after a comma inside the attribute' => "<?php\n#[Middleware(1, get(Au§",
    'a call after a comma in a method body' => "<?php\n#[Middleware('x')]\nclass A\n{\n    public function f(): void\n    {\n        \$this->run(1, get(Au§",
    'brackets right behind the name' => "<?php\n#[Foo, Middleware[[Au§",
    'after a space behind a name' => "<?php\n#[Middleware(Au §",
    'after a name and a comment' => "<?php\n#[Middleware(Au /* done */§",
    'a name separated by a space from the next part' => "<?php\n#[Middleware(App Au§",
    'after a finished string' => "<?php\n#[Middleware('Au'§",
    'after a class constant' => "<?php\n#[Middleware(Auth::class§",
    'after a class constant and a space' => "<?php\n#[Middleware(Auth::class §",
    'inside a class constant name' => "<?php\n#[Middleware(Foo::cl§",
    'after a double colon' => "<?php\n#[Middleware(Foo::§",
    'a joined string' => "<?php\n#[Middleware('a' . 'b§",
    'a string with a variable' => "<?php\n#[Middleware(\"a \$b c§",
    'a key of an array' => "<?php\n#[Middleware(['key' => §",
    'the value of a key of an array' => "<?php\n#[Middleware(['key' => Au§",
    'a nested array' => "<?php\n#[Middleware([[Au§",
    'a nested array behind a key' => "<?php\n#[Middleware(['key' => [Au§",
    'an array that is not an argument' => "<?php\n#[Middleware(1 + [Au§",
    'an array of a call' => "<?php\n#[Middleware(foo([Au§",
    'a string open since an earlier line' => "<?php\n#[Middleware('open\nAu§",
    'a double quoted string open since an earlier line' => "<?php\n#[Middleware(\"open\nAu§",
    'an empty value with a name directly after it' => "<?php\n#[Middleware(§Auth::class)]",
    'an empty value with a backslash directly after it' => "<?php\n#[Middleware(§\\App\\Auth::class)]",
    'a number' => "<?php\n#[Middleware(12§",
    'a variable' => "<?php\n#[Middleware(\$a§",
    'no attribute at all' => "<?php\nfoo(Au§",
]);

it('replaces the rest of the name and the class suffix after the cursor', function (
    string $marked,
    string $replaced,
): void {
    $argument = argumentReadAtMarker($marked);
    $text = str_replace('§', '', $marked);

    expect(substr($text, $argument->start, $argument->end - $argument->start))->toBe($replaced);
})->with([
    'the rest of the name' => ["<?php\n#[Middleware(Au§th)]", 'Auth'],
    'the rest of the name and the class suffix' => ["<?php\n#[Middleware(Au§th::class)]", 'Auth::class'],
    'the class suffix behind a finished name' => ["<?php\n#[Middleware(Auth§::class)]", 'Auth::class'],
    'half a class suffix' => ["<?php\n#[Middleware(Auth§::cl)]", 'Auth::cl'],
    'only the double colon' => ["<?php\n#[Middleware(Auth§::)]", 'Auth::'],
    'the rest of a qualified name' => ["<?php\n#[Middleware(App\\Au§th\\Foo::class, B::class)]", 'App\\Auth\\Foo::class'],
    'nothing behind the cursor' => ["<?php\n#[Middleware(Auth§", 'Auth'],
    'a space ends the name' => ["<?php\n#[Middleware(Au§th ::class)]", 'Auth'],
    'an empty value with a class suffix' => ["<?php\n#[Middleware(§::class)]", '::class'],
    'an empty value with a double colon' => ["<?php\n#[Middleware(§::)]", '::'],
    'an empty value with nothing behind it' => ["<?php\n#[Middleware(§)]", ''],
    'an empty value before a comma' => ["<?php\n#[Middleware(§, B::class)]", ''],
    'an element of an array' => ["<?php\n#[Middleware([Au§th::class, B::class])]", 'Auth::class'],
    'code behind it that does not parse' => ["<?php\n#[Middleware(Au§th::class\nclass {{ \$", 'Auth::class'],
]);

it('replaces the rest of the class or path segment in a string', function (
    string $marked,
    string $replaced,
): void {
    $argument = argumentReadAtMarker($marked);
    $text = str_replace('§', '', $marked);

    expect(substr($text, $argument->start, $argument->end - $argument->start))->toBe($replaced);
})->with([
    'the rest of a class, closed' => ["<?php\n#[Middleware('App\\Au§th')]", 'App\\Auth'],
    'the rest of a class, not closed' => ["<?php\n#[Middleware('App\\Au§th)]", 'App\\Auth'],
    'a path segment keeps the rest of the path' => ["<?php\n#[Get('/po§sts/{id}')]", '/posts'],
    'a path segment, not closed' => ["<?php\n#[Get('/po§sts/{id})]", '/posts'],
    'a double quoted string' => ["<?php\n#[Middleware(\"App\\Au§th\")]", 'App\\Auth'],
    'an empty string' => ["<?php\n#[Middleware('§')]", ''],
    'an empty string, not closed' => ["<?php\n#[Middleware('§)]", ''],
    'stops at a comma' => ["<?php\n#[Middleware(['App\\Au§th', 'B'])]", 'App\\Auth'],
    'stops at a space' => ["<?php\n#[Middleware('App\\Au§th B')]", 'App\\Auth'],
    'stops at a bracket' => ["<?php\n#[Middleware(['App\\Au§th])]", 'App\\Auth'],
    'stops at a parenthesis' => ["<?php\n#[Middleware('App\\Au§th(", 'App\\Auth'],
    'stops at the end of the line' => ["<?php\n#[Middleware('App\\Au§th\nclass A {}", 'App\\Auth'],
    'stops at the end of the text' => ["<?php\n#[Middleware('App\\Au§th", 'App\\Auth'],
    'stops at a quote of the other kind' => ["<?php\n#[Middleware(\"App\\Au§th'\")]", 'App\\Auth'],
]);

it('reads class level and method level attributes with code behind the cursor that does not parse', function (
    string $marked,
    int $position,
): void {
    $argument = argumentReadAtMarker($marked);

    expect($argument?->attribute)->toBe(READER_MIDDLEWARE)
        ->and($argument?->position)->toBe($position)
        ->and($argument?->partial)->toBe('Au');
})->with([
    'class level' => ["<?php\nnamespace App;\n\n#[Middleware(Au§\nclass A { function ( ] ) {", 0],
    'method level' => ["<?php\nnamespace App;\n\nclass A\n{\n    #[Middleware(1, Au§\n    public function ( ] ) {", 1],
    'method level in an interleaved group' => ["<?php\nclass A\n{\n    #[Foo]\n    #[Middleware([A::class], Au§\n    public function ] ) {\n}", 1],
]);
