<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\ValueObject\MiddlewareEntry;
use Marko\CodeIndexer\ValueObject\ObserverEntry;
use Marko\CodeIndexer\ValueObject\PluginEntry;
use Marko\CodeIndexer\ValueObject\RouteEntry;
use Marko\Lsp\Features\AttributeFeature;

function makeAttributeIndex(
    array $observers = [],
    array $plugins = [],
    array $routes = [],
    array $middleware = [],
): IndexCache {
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    return new class ($observers, $plugins, $routes, $middleware) extends IndexCache
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(
            private readonly array $observers,
            private readonly array $plugins,
            private readonly array $routes,
            private readonly array $middleware,
        ) {}

        public function getObservers(): array
        {
            return $this->observers;
        }

        public function getPlugins(): array
        {
            return $this->plugins;
        }

        public function getRoutes(): array
        {
            return $this->routes;
        }

        public function getMiddleware(): array
        {
            return $this->middleware;
        }
    };
}

/**
 * Completes at the `|` of a marked document.
 *
 * @return list<array<string, mixed>>
 */
function attributeFeatureCompleteAt(
    AttributeFeature $feature,
    string $marked,
): array {
    $offset = strpos($marked, '|');
    $text = substr($marked, 0, $offset) . substr($marked, $offset + 1);
    $before = substr($text, 0, $offset);
    $line = substr_count($before, "\n");
    $character = $offset - (strrpos($before, "\n") === false ? 0 : strrpos($before, "\n") + 1);

    return $feature->complete($text, $line, $character);
}

it('offers event classes in Observer event parameter completion', function (): void {
    $index = makeAttributeIndex(
        observers: [
            new ObserverEntry('App\Observers\OrderObserver', 'App\Events\OrderPlaced', 'handle', 10),
            new ObserverEntry('App\Observers\UserObserver', 'App\Events\UserRegistered', 'handle', 10),
        ],
    );
    $feature = new AttributeFeature($index);

    $items = attributeFeatureCompleteAt($feature, "<?php\n#[Observer(event: 'App\\Events\\Order|");

    expect($items)->toHaveCount(1)
        ->and($items[0]['label'])->toBe('App\Events\OrderPlaced')
        ->and($items[0]['kind'])->toBe(7);
});

it('offers class references in Plugin target parameter completion', function (): void {
    $index = makeAttributeIndex(
        plugins: [
            new PluginEntry('App\Plugins\CartPlugin', 'App\Services\CartService', 'beforeAdd', 'before', 10),
            new PluginEntry('App\Plugins\OrderPlugin', 'App\Services\OrderService', 'afterCreate', 'after', 10),
        ],
    );
    $feature = new AttributeFeature($index);

    $items = attributeFeatureCompleteAt($feature, "<?php\n#[Plugin(target: 'App\\Services\\Cart|");

    expect($items)->toHaveCount(1)
        ->and($items[0]['label'])->toBe('App\Services\CartService')
        ->and($items[0]['kind'])->toBe(7);
});

it('validates Command name format and flags invalid names as diagnostic', function (): void {
    $index = makeAttributeIndex();
    $feature = new AttributeFeature($index);

    $documentText = "<?php\n#[Command(name: 'Foo')]\nclass FooCommand {}\n#[Command(name: 'group:')]\nclass EmptyCommand {}\n#[Command(name: 'group:cmd')]\nclass GroupCmd {}";
    $diagnostics = $feature->diagnostics($documentText);

    expect($diagnostics)->toHaveCount(2)
        ->and($diagnostics[0]['code'])->toBe('marko.command.invalid_name')
        ->and($diagnostics[0]['message'])->toBe(
            "Invalid command name format: Foo (expected lowercase 'name' or 'group:command')",
        )
        ->and($diagnostics[0]['severity'])->toBe(1)
        ->and($diagnostics[1]['code'])->toBe('marko.command.invalid_name')
        ->and($diagnostics[1]['message'])->toBe(
            "Invalid command name format: group: (expected lowercase 'name' or 'group:command')",
        )
        ->and($diagnostics[1]['severity'])->toBe(1);
});

it('accepts a single-word command name', function (): void {
    $feature = new AttributeFeature(makeAttributeIndex());

    $documentText = "<?php\n#[Command(name: 'list')]\nclass ListCommand {}\n#[Command(name: 'cache-clear')]\nclass ClearCommand {}";

    expect($feature->diagnostics($documentText))->toBeEmpty();
});

it('does not offer completion outside of Marko attributes', function (): void {
    $index = makeAttributeIndex(
        observers: [
            new ObserverEntry('App\Observers\OrderObserver', 'App\Events\OrderPlaced', 'handle', 10),
        ],
    );
    $feature = new AttributeFeature($index);

    $items = attributeFeatureCompleteAt($feature, "<?php\n\$config->get(\"some.key|\"");

    expect($items)->toBeEmpty();
});

it('offers every middleware class in the Middleware attribute', function (): void {
    $feature = new AttributeFeature(makeAttributeIndex(middleware: [
        new MiddlewareEntry('App\Http\AuthMiddleware', 'app/web'),
        new MiddlewareEntry('App\Http\ThrottleMiddleware', 'app/web'),
    ]));
    $both = ['AuthMiddleware', 'ThrottleMiddleware'];
    $cases = [
        'empty' => ["<?php\n#[Middleware(|)]\nclass A {}\n", $both],
        'partial' => ["<?php\n#[Middleware(thr|)]\nclass A {}\n", ['ThrottleMiddleware']],
        'array element' => ["<?php\n#[Middleware([Other::class, |])]\nclass A {}\n", $both],
        'several lines' => ["<?php\n#[Middleware([\n    Other::class,\n    Au|\n])]\nclass A {}\n", ['AuthMiddleware']],
        'in a group' => ["<?php\n#[Get('/x'), Middleware(|)]\nclass A {}\n", $both],
        'named' => ["<?php\n#[Middleware(middleware: |)]\nclass A {}\n", $both],
        'qualified partial' => ["<?php\n#[Middleware(Http\\Au|)]\nclass A {}\n", ['AuthMiddleware']],
    ];

    foreach ($cases as $name => [$marked, $expected]) {
        $items = attributeFeatureCompleteAt($feature, $marked);

        expect(array_column($items, 'label'))->toBe($expected, $name);
    }

    $items = attributeFeatureCompleteAt(
        $feature,
        "<?php\n\nnamespace App\\Pages;\n\n#[Middleware(Au|)]\nclass A {}\n",
    );

    expect($items)->toBe([
        [
            'label' => 'AuthMiddleware',
            'kind' => 7,
            'detail' => 'App\Http\AuthMiddleware',
            'filterText' => 'AuthMiddleware',
            'textEdit' => [
                'range' => [
                    'start' => ['line' => 4, 'character' => 13],
                    'end' => ['line' => 4, 'character' => 15],
                ],
                'newText' => 'AuthMiddleware::class',
            ],
            'additionalTextEdits' => [
                [
                    'range' => [
                        'start' => ['line' => 2, 'character' => 20],
                        'end' => ['line' => 2, 'character' => 20],
                    ],
                    'newText' => "\n\nuse App\\Http\\AuthMiddleware;",
                ],
            ],
        ],
    ]);
});

it('offers the class name as a string inside quotes', function (): void {
    $feature = new AttributeFeature(makeAttributeIndex(middleware: [
        new MiddlewareEntry('App\Http\AuthMiddleware', 'app/web'),
        new MiddlewareEntry('App\Http\ThrottleMiddleware', 'app/web'),
    ]));
    $cases = [
        'single quotes, single backslashes' => [
            "<?php\n#[Middleware('App\\Http\\Au|')]\n",
            'App\Http\AuthMiddleware',
            'App\Http\AuthMiddleware',
        ],
        'single quotes, doubled backslashes' => [
            "<?php\n#[Middleware('App\\\\Http\\\\Au|')]\n",
            'App\\\\Http\\\\AuthMiddleware',
            'App\\\\Http\\\\AuthMiddleware',
        ],
        'double quotes, single backslashes' => [
            "<?php\n#[Middleware(\"App\\Http\\Au|\")]\n",
            'App\\\\Http\\\\AuthMiddleware',
            'App\\\\Http\\\\AuthMiddleware',
        ],
        'double quotes, doubled backslashes' => [
            "<?php\n#[Middleware(\"App\\\\Http\\\\Au|\")]\n",
            'App\\\\Http\\\\AuthMiddleware',
            'App\\\\Http\\\\AuthMiddleware',
        ],
        'a leading backslash is dropped from the result and kept to filter' => [
            "<?php\n#[Middleware('\\App\\Http\\Au|')]\n",
            'App\Http\AuthMiddleware',
            '\App\Http\AuthMiddleware',
        ],
        'a short partial' => [
            "<?php\n#[Middleware('thr|')]\n",
            'App\Http\ThrottleMiddleware',
            'App\Http\ThrottleMiddleware',
        ],
    ];

    foreach ($cases as $name => [$marked, $newText, $filterText]) {
        $items = attributeFeatureCompleteAt($feature, $marked);

        expect($items)->toHaveCount(1, $name)
            ->and($items[0]['label'])->toBe(str_replace('\\\\', '\\', ltrim($filterText, '\\')), $name)
            ->and($items[0]['kind'])->toBe(7, $name)
            ->and($items[0]['textEdit']['newText'])->toBe($newText, $name)
            ->and($items[0]['filterText'])->toBe($filterText, $name)
            ->and(isset($items[0]['additionalTextEdits']))->toBeFalse($name);
    }
});

it('offers event and target classes for a positional and a named argument', function (): void {
    $feature = new AttributeFeature(makeAttributeIndex(
        observers: [
            new ObserverEntry('App\Observers\A', 'App\Events\OrderPlaced', 'handle', 10),
            new ObserverEntry('App\Observers\B', '\App\Events\Saved', 'handle', 10),
            new ObserverEntry('App\Observers\C', 'App\Events\OrderPlaced', 'handle', 20),
            new ObserverEntry('App\Observers\D', 'order.placed', 'handle', 10),
            new ObserverEntry('App\Observers\E', '', 'handle', 10),
        ],
        plugins: [
            new PluginEntry('App\Plugins\P', 'App\Services\CartService', 'add', 'before', 10),
            new PluginEntry('App\Plugins\Q', '\App\Services\Mailer', 'send', 'after', 10),
            new PluginEntry('App\Plugins\R', 'not a class', 'send', 'after', 10),
        ],
    ));
    $cases = [
        'observer, positional' => ["<?php\n#[Observer(|)]\n", ['OrderPlaced', 'Saved']],
        'observer, named' => ["<?php\n#[Observer(event: |)]\n", ['OrderPlaced', 'Saved']],
        'observer, partial' => ["<?php\n#[Observer(sav|)]\n", ['Saved']],
        'plugin, positional' => ["<?php\n#[Plugin(|)]\n", ['CartService', 'Mailer']],
        'plugin, named' => ["<?php\n#[Plugin(target: |)]\n", ['CartService', 'Mailer']],
    ];

    foreach ($cases as $name => [$marked, $expected]) {
        expect(array_column(attributeFeatureCompleteAt($feature, $marked), 'label'))->toBe($expected, $name);
    }

    $items = attributeFeatureCompleteAt($feature, "<?php\n\nnamespace App;\n\n#[Observer(Sa|)]\n");

    expect($items[0]['detail'])->toBe('App\Events\Saved')
        ->and($items[0]['textEdit']['newText'])->toBe('Saved::class')
        ->and($items[0]['additionalTextEdits'])->toHaveCount(1);
});

it('offers the next segment of the known paths in a route attribute', function (): void {
    $routes = array_map(
        fn (string $path): RouteEntry => new RouteEntry('GET', $path, 'App\Http\Controller', 'index'),
        ['/posts', '/posts/{id}', '/admin/users/{id}', '', '/posts'],
    );
    $feature = new AttributeFeature(makeAttributeIndex(routes: $routes));
    $cases = [
        'nothing typed' => ["#[Get('|')]", ['/admin', '/posts']],
        'a whole segment' => ["#[Get('/posts|')]", ['/posts/{id}']],
        'a directory' => ["#[Get('/admin/|')]", ['/admin/users']],
        'a partial segment' => ["#[Get('/po|')]", ['/posts']],
        'a deeper path' => ["#[Get('/admin/users/|')]", ['/admin/users/{id}']],
        'a full path' => ["#[Get('/posts/{id}|')]", []],
        'double quotes' => ['#[Get("/posts|")]', ['/posts/{id}']],
        'named' => ["#[Get(path: '|')]", ['/admin', '/posts']],
        'Post' => ["#[Post('/posts|')]", ['/posts/{id}']],
        'Put' => ["#[Put('/posts|')]", ['/posts/{id}']],
        'Patch' => ["#[Patch('/posts|')]", ['/posts/{id}']],
        'Delete' => ["#[Delete('/posts|')]", ['/posts/{id}']],
        'Head' => ["#[Head('/posts|')]", ['/posts/{id}']],
        'Options' => ["#[Options('/posts|')]", ['/posts/{id}']],
    ];

    foreach ($cases as $name => [$marked, $expected]) {
        $items = attributeFeatureCompleteAt($feature, "<?php\n" . $marked);

        expect(array_column($items, 'label'))->toBe($expected, $name);
    }

    $items = attributeFeatureCompleteAt($feature, "<?php\n#[Get('/po|')]");

    expect($items)->toBe([
        [
            'label' => '/posts',
            'kind' => 14,
            'filterText' => '/posts',
            'textEdit' => [
                'range' => [
                    'start' => ['line' => 1, 'character' => 7],
                    'end' => ['line' => 1, 'character' => 10],
                ],
                'newText' => '/posts',
            ],
        ],
    ]);
});

it('offers a route path that is all digits', function (): void {
    $routes = array_map(
        fn (string $path): RouteEntry => new RouteEntry('GET', $path, 'App\Http\Controller', 'index'),
        ['2024', '9', '10', '/posts', '9'],
    );
    $feature = new AttributeFeature(makeAttributeIndex(routes: $routes));

    $items = attributeFeatureCompleteAt($feature, "<?php\n#[Get('|')]");

    expect(array_column($items, 'label'))->toBe(['/posts', '10', '2024', '9'])
        ->and(array_column($items, 'filterText'))->toBe(['/posts', '10', '2024', '9']);
});

it(
    'offers nothing in other arguments of a route attribute, outside quotes, and in an array of Observer or Plugin',
    function (): void {
        $feature = new AttributeFeature(makeAttributeIndex(
            observers: [new ObserverEntry('App\Observers\A', 'App\Events\OrderPlaced', 'handle', 10)],
            plugins: [new PluginEntry('App\Plugins\P', 'App\Services\CartService', 'add', 'before', 10)],
            routes: [new RouteEntry('GET', '/posts', 'App\Http\Controller', 'index')],
            middleware: [new MiddlewareEntry('App\Http\AuthMiddleware', 'app/web')],
        ));
        $cases = [
            'a second positional argument' => "#[Get('/posts', '|')]",
            'another named argument' => "#[Get('/posts', name: '|')]",
            'the middleware argument of a route' => "#[Get('/posts', middleware: ['|'])]",
            'a named argument of Middleware' => '#[Middleware(other: |)]',
            'a path outside quotes' => '#[Get(|)]',
            'a named path outside quotes' => '#[Get(path: |)]',
            'a path in an array' => "#[Get(['|'])]",
            'an Observer in an array' => '#[Observer([|])]',
            'a named Observer in an array' => '#[Observer(event: [|])]',
            'a Plugin in an array' => '#[Plugin([|])]',
            'a named Plugin in an array' => '#[Plugin(target: [|])]',
        ];

        foreach ($cases as $name => $marked) {
            expect(attributeFeatureCompleteAt($feature, "<?php\n" . $marked))->toBeEmpty($name);
        }
    },
);

it('does not read the index when the cursor is not in a known argument', function (): void {
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    $index = new class () extends IndexCache
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct() {}

        public function getObservers(): array
        {
            throw new RuntimeException('the index was read');
        }

        public function getPlugins(): array
        {
            throw new RuntimeException('the index was read');
        }

        public function getRoutes(): array
        {
            throw new RuntimeException('the index was read');
        }

        public function getMiddleware(): array
        {
            throw new RuntimeException('the index was read');
        }
    };
    $feature = new AttributeFeature($index);
    $cases = [
        'no attribute' => '$value = [|];',
        'an attribute of another library' => '#[Other(|)]',
        'another argument of a route' => "#[Get('/posts', name: '|')]",
        'a path outside quotes' => '#[Get(|)]',
        'an array of Observer' => '#[Observer([|])]',
        'a comment' => "// #[Middleware(|\nclass A {}",
        'a string that is not an argument' => "\$text = '#[Middleware(|';",
    ];

    foreach ($cases as $name => $marked) {
        expect(attributeFeatureCompleteAt($feature, "<?php\n" . $marked))->toBeEmpty($name);
    }
});
