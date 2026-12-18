<?php

declare(strict_types=1);

use Marko\Lsp\Features\PhpImports;

it('resolves a name through an import whatever the case of the alias', function (): void {
    $tokens = array_values(array_filter(
        PhpToken::tokenize("<?php\nuse App\\Http\\AuthMiddleware as Gate;\nnew gate\\Sub();\n"),
        fn (PhpToken $token): bool => !$token->isIgnorable(),
    ));
    $imports = new PhpImports();
    $map = $imports->parse($tokens, 1);
    $name = array_find(
        array_reverse($tokens),
        fn (PhpToken $token): bool => $token->id === T_NAME_QUALIFIED,
    );

    expect($map)->toBe(['Gate' => 'App\Http\AuthMiddleware'])
        ->and($imports->resolve($name, 'App', $map))->toBe('App\Http\AuthMiddleware\Sub');
});
