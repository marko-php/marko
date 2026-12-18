<?php

declare(strict_types=1);

use Marko\CodeIndexer\Attributes\AttributeParser;
use Marko\CodeIndexer\ValueObject\MiddlewareEntry;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\CodeIndexer\ValueObject\PluginEntry;

$fixtureBase = dirname(__DIR__, 2) . '/Fixtures/AttributeFixtures';

$fixtureModule = new ModuleInfo(
    name: 'fixture/attributefixtures',
    path: $fixtureBase,
    namespace: 'Fixture\AttributeFixtures',
);

it('parses class-level Observer attributes with event class reference', function () use ($fixtureModule): void {
    $parser = new AttributeParser();
    $observers = $parser->observers($fixtureModule);

    expect($observers)->toHaveCount(1);

    $entry = $observers[0];
    expect($entry->class)->toEndWith('UserCreatedObserver')
        ->and($entry->event)->toBe('Fixture\AttributeFixtures\Events\UserCreated')
        ->and($entry->sortOrder)->toBe(10);
});

it('records syntax-error files as diagnostics without aborting the scan', function (): void {
    // Create a module that includes a broken file alongside valid ones
    $tmpDir = sys_get_temp_dir() . '/marko-diag-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir . '/src', 0777, true);

    file_put_contents($tmpDir . '/src/GoodObserver.php', <<<'PHP'
        <?php
        declare(strict_types=1);
        namespace Diag\Module;
        use Marko\Core\Attributes\Observer;
        #[Observer(event: 'Diag\Module\Events\SomeEvent', priority: 5)]
        class GoodObserver {}
        PHP);

    file_put_contents($tmpDir . '/src/BrokenFile.php', <<<'PHP'
        <?php
        declare(strict_types=1);
        namespace Diag\Module;
        class Broken { public function oops(: void {} }
        PHP);

    $module = new ModuleInfo(
        name: 'diag/module',
        path: $tmpDir,
        namespace: 'Diag\Module',
    );

    $parser = new AttributeParser();
    $observers = $parser->observers($module);

    // Valid file was still parsed
    expect($observers)->toHaveCount(1)
        ->and($observers[0]->class)->toEndWith('GoodObserver');

    // Broken file recorded in diagnostics
    $diagnostics = $parser->diagnostics();
    expect($diagnostics)->toHaveCount(1)
        ->and($diagnostics[0]['file'])->toContain('BrokenFile.php')
        ->and($diagnostics[0]['error'])->not->toBeEmpty();
});

it(
    'does not require target classes to be autoloadable (pure AST traversal, no class loading)',
    function (): void {
        // Create a temporary module pointing to a file that references non-autoloadable classes
        $tmpDir = sys_get_temp_dir() . '/marko-ast-test-' . bin2hex(random_bytes(6));
        mkdir($tmpDir . '/src', 0777, true);

        file_put_contents($tmpDir . '/src/NonAutoloadableObserver.php', <<<'PHP'
        <?php
        declare(strict_types=1);
        namespace NonAutoloadable\Module;
        use NonAutoloadable\Completely\FakeAttribute\Observer;
        use NonAutoloadable\Completely\FakeEvent\SomethingHappened;
        #[Observer(event: 'NonAutoloadable\Completely\FakeEvent\SomethingHappened', priority: 0)]
        class NonAutoloadableObserver {}
        PHP);

        $module = new ModuleInfo(
            name: 'non/autoloadable',
            path: $tmpDir,
            namespace: 'NonAutoloadable\Module',
        );

        // Parser should NOT throw — it uses AST, not class_exists / reflection
        $parser = new AttributeParser();

        // The attribute FQN won't match Marko\Core\Attributes\Observer, so result is empty —
        // but crucially, no exception is thrown even though the classes don't exist.
        expect(fn () => $parser->observers($module))->not->toThrow(Throwable::class);
    },
);

it(
    'resolves short attribute names via file use statements to fully qualified class names',
    function () use ($fixtureModule): void {
        // The fixture files use short names like `Observer`, `Plugin`, etc. via `use` statements.
        // The NameResolver must expand them to FQNs for matching to work.
        $parser = new AttributeParser();

        // If NameResolver was NOT used, none of these would return results
        // because the attribute names would remain unresolved short names.
        expect($parser->observers($fixtureModule))->not->toBeEmpty()
                ->and($parser->plugins($fixtureModule))->not->toBeEmpty()
                ->and($parser->preferences($fixtureModule))->not->toBeEmpty()
                ->and($parser->commands($fixtureModule))->not->toBeEmpty()
                ->and($parser->routes($fixtureModule))->not->toBeEmpty();
    },
);

it('returns empty entries for modules with no attributes', function (): void {
    $emptyModule = new ModuleInfo(
        name: 'empty/module',
        path: sys_get_temp_dir() . '/marko-test-empty-' . bin2hex(random_bytes(6)),
        namespace: 'Empty\Module',
    );
    $parser = new AttributeParser();

    expect($parser->observers($emptyModule))->toBeEmpty()
        ->and($parser->plugins($emptyModule))->toBeEmpty()
        ->and($parser->preferences($emptyModule))->toBeEmpty()
        ->and($parser->commands($emptyModule))->toBeEmpty()
        ->and($parser->routes($emptyModule))->toBeEmpty();
});

it('skips classes outside the specified module namespace', function () use ($fixtureBase): void {
    $wrongModule = new ModuleInfo(
        name: 'other/module',
        path: $fixtureBase,
        namespace: 'Other\Namespace',
    );
    $parser = new AttributeParser();

    expect($parser->observers($wrongModule))->toBeEmpty()
        ->and($parser->plugins($wrongModule))->toBeEmpty()
        ->and($parser->preferences($wrongModule))->toBeEmpty()
        ->and($parser->commands($wrongModule))->toBeEmpty()
        ->and($parser->routes($wrongModule))->toBeEmpty();
});

it('parses DisableRoute attributes on overridden methods', function () use ($fixtureModule): void {
    $parser = new AttributeParser();
    $routes = $parser->routes($fixtureModule);

    $disabled = array_values(array_filter($routes, fn ($e) => $e->method === 'DISABLED'));

    expect($disabled)->toHaveCount(1);

    $entry = $disabled[0];
    expect($entry->action)->toBe('disabled')
        ->and($entry->class)->toEndWith('PostController');
});

it(
    'parses route attributes Get/Post/Put/Patch/Delete with path and middleware',
    function () use ($fixtureModule): void {
        $parser = new AttributeParser();
        $routes = $parser->routes($fixtureModule);

        $active = array_values(array_filter($routes, fn ($e) => $e->method !== 'DISABLED'));

        expect($active)->toHaveCount(8);

        $byAction = [];
        foreach ($active as $entry) {
            $byAction[$entry->action] = $entry;
        }

        expect($byAction['index']->method)->toBe('GET')
            ->and($byAction['index']->path)->toBe('/posts')
            ->and($byAction['show']->method)->toBe('GET')
            ->and($byAction['show']->path)->toBe('/posts/{id}')
            ->and($byAction['store']->method)->toBe('POST')
            ->and($byAction['update']->method)->toBe('PUT')
            ->and($byAction['patch']->method)->toBe('PATCH')
            ->and($byAction['destroy']->method)->toBe('DELETE');
    },
);

it('indexes Head and Options route attributes', function () use ($fixtureModule): void {
    $routes = new AttributeParser()->routes($fixtureModule);

    $byAction = [];
    foreach ($routes as $entry) {
        $byAction[$entry->action] = $entry;
    }

    expect($byAction['head']->method)->toBe('HEAD')
        ->and($byAction['head']->path)->toBe('/posts/{id}')
        ->and($byAction['options']->method)->toBe('OPTIONS')
        ->and($byAction['options']->path)->toBe('/posts');
});

it('parses Command attributes from class-level declarations', function () use ($fixtureModule): void {
    $parser = new AttributeParser();
    $commands = $parser->commands($fixtureModule);

    expect($commands)->toHaveCount(1);

    $entry = $commands[0];
    expect($entry->name)->toBe('fixture:install')
        ->and($entry->class)->toEndWith('InstallCommand')
        ->and($entry->description)->toBe('Install fixtures');
});

it(
    'parses Preference attributes and maps replacement class to replaced class',
    function () use ($fixtureModule): void {
        $parser = new AttributeParser();
        $preferences = $parser->preferences($fixtureModule);

        expect($preferences)->toHaveCount(1);

        $entry = $preferences[0];
        expect($entry->implementation)->toEndWith('CustomLoggerPreference')
            ->and($entry->interface)->toBe('Fixture\AttributeFixtures\Services\Logger')
            ->and($entry->module)->toBe('fixture/attributefixtures');
    },
);

it('parses Plugin attributes and associates methods to target class', function () use ($fixtureModule): void {
    $parser = new AttributeParser();
    $plugins = $parser->plugins($fixtureModule);

    expect($plugins)->toHaveCount(2);

    foreach ($plugins as $entry) {
        expect($entry->class)->toEndWith('PaymentPlugin')
            ->and($entry->target)->toBe('Fixture\AttributeFixtures\Services\PaymentService');
    }
});

it('parses method-level After attributes with sortOrder', function () use ($fixtureModule): void {
    $parser = new AttributeParser();
    $plugins = $parser->plugins($fixtureModule);

    $after = array_values(array_filter($plugins, fn ($e) => $e->type === 'after'));

    expect($after)->toHaveCount(1);

    $entry = $after[0];
    expect($entry->class)->toEndWith('PaymentPlugin')
        ->and($entry->target)->toBe('Fixture\AttributeFixtures\Services\PaymentService')
        ->and($entry->method)->toBe('process')
        ->and($entry->type)->toBe('after')
        ->and($entry->sortOrder)->toBe(20);
});

it('parses method-level Before attributes with sortOrder and target method', function () use ($fixtureModule): void {
    $parser = new AttributeParser();
    $plugins = $parser->plugins($fixtureModule);

    $before = array_values(array_filter($plugins, fn ($e) => $e->type === 'before'));

    expect($before)->toHaveCount(1);

    $entry = $before[0];
    expect($entry->class)->toEndWith('PaymentPlugin')
        ->and($entry->target)->toBe('Fixture\AttributeFixtures\Services\PaymentService')
        ->and($entry->method)->toBe('process')
        ->and($entry->type)->toBe('before')
        ->and($entry->sortOrder)->toBe(10);
});

it('records a diagnostic and continues when a source file cannot be read', function (): void {
    $tmpDir = sys_get_temp_dir() . '/marko-unreadable-test-' . bin2hex(random_bytes(6));
    mkdir($tmpDir . '/src', 0777, true);

    file_put_contents($tmpDir . '/src/GoodObserver.php', <<<'PHP'
        <?php
        declare(strict_types=1);
        namespace Diag\Module;
        use Marko\Core\Attributes\Observer;
        #[Observer(event: 'Diag\Module\Events\SomeEvent', priority: 5)]
        class GoodObserver {}
        PHP);

    $locked = $tmpDir . '/src/Locked.php';
    file_put_contents($locked, "<?php\nnamespace Diag\\Module;\nclass Locked {}\n");
    chmod($locked, 0000);

    $parser = new AttributeParser();
    $module = new ModuleInfo(name: 'diag/module', path: $tmpDir, namespace: 'Diag\Module');

    try {
        $observers = $parser->observers($module);
    } finally {
        chmod($locked, 0644);
        unlink($locked);
        unlink($tmpDir . '/src/GoodObserver.php');
        rmdir($tmpDir . '/src');
        rmdir($tmpDir);
    }

    $diagnostics = $parser->diagnostics();

    expect($observers)->toHaveCount(1)
        ->and($diagnostics)->toHaveCount(1)
        ->and($diagnostics[0]['file'])->toEndWith('Locked.php')
        ->and($diagnostics[0]['error'])->toContain('Permission denied');
})->skip(fn () => function_exists('posix_geteuid')
    && posix_geteuid() === 0, 'root can read any file');

/**
 * Parse a plugin class whose only method carries the given attribute lines.
 *
 * @return list<PluginEntry>
 */
function attributeParserTestPlugins(
    string $attributes,
    string $target = "'Sort\\\\Module\\\\Target'",
): array {
    $tmpDir = sys_get_temp_dir() . '/marko-plugin-sort-order-test-' . bin2hex(random_bytes(8));
    mkdir($tmpDir . '/src', 0777, true);
    $file = $tmpDir . '/src/SortOrderPlugin.php';

    file_put_contents($file, <<<PHP
        <?php
        declare(strict_types=1);
        namespace Sort\\Module;
        use Marko\\Core\\Attributes\\After;
        use Marko\\Core\\Attributes\\Before;
        use Marko\\Core\\Attributes\\Plugin;
        #[Plugin(target: $target)]
        class SortOrderPlugin
        {
            public const int SORT_ORDER = 100;

            $attributes
            public function hook(): void {}
        }
        PHP);

    try {
        return new AttributeParser()->plugins(
            new ModuleInfo(name: 'sort/module', path: $tmpDir, namespace: 'Sort\Module'),
        );
    } finally {
        unlink($file);
        rmdir($tmpDir . '/src');
        rmdir($tmpDir);
    }
}

it('reads a negative sort order of a plugin', function (): void {
    $plugins = attributeParserTestPlugins("#[Before(sortOrder: -10)]\n    #[After(sortOrder: -5)]");

    expect($plugins)->toHaveCount(2)
        ->and($plugins[0]->type)->toBe('before')
        ->and($plugins[0]->sortOrder)->toBe(-10)
        ->and($plugins[0]->sortOrderKnown)->toBeTrue()
        ->and($plugins[1]->type)->toBe('after')
        ->and($plugins[1]->sortOrder)->toBe(-5)
        ->and($plugins[1]->sortOrderKnown)->toBeTrue();
});

it('reads the method of a plugin attribute given as its second positional argument', function (): void {
    $plugins = attributeParserTestPlugins("#[Before(10, 'save')]\n    #[After(20, 'load')]");

    expect($plugins)->toHaveCount(2)
        ->and($plugins[0]->sortOrder)->toBe(10)
        ->and($plugins[0]->method)->toBe('save')
        ->and($plugins[1]->sortOrder)->toBe(20)
        ->and($plugins[1]->method)->toBe('load');
});

it('marks a plugin sort order it cannot read as unknown', function (): void {
    $plugins = attributeParserTestPlugins("#[Before(sortOrder: self::SORT_ORDER)]\n    #[After(sortOrder: 50 + 50)]");

    expect($plugins)->toHaveCount(2)
        ->and($plugins[0]->type)->toBe('before')
        ->and($plugins[0]->sortOrder)->toBe(0)
        ->and($plugins[0]->sortOrderKnown)->toBeFalse()
        ->and($plugins[1]->type)->toBe('after')
        ->and($plugins[1]->sortOrder)->toBe(0)
        ->and($plugins[1]->sortOrderKnown)->toBeFalse();
});

it('stores a plugin target written as a class constant as unreadable', function (string $target): void {
    $plugins = attributeParserTestPlugins('#[Before]', $target);

    expect($plugins)->toHaveCount(1)
        ->and($plugins[0]->target)->toBe('')
        ->and($plugins[0]->method)->toBe('hook');
})->with([
    'self constant' => ['self::TARGET'],
    'constant of another class' => ['Targets::SERVICE'],
]);

it('reads a plugin target written as ::class or as a string', function (string $target): void {
    $plugins = attributeParserTestPlugins('#[Before]', $target);

    expect($plugins)->toHaveCount(1)
        ->and($plugins[0]->target)->toBe('Sort\\Module\\Target');
})->with([
    'class constant' => ['Target::class'],
    'fully qualified class constant' => ['\\Sort\\Module\\Target::class'],
    'string' => ["'Sort\\\\Module\\\\Target'"],
]);

it('knows the sort order of a plugin that does not set one', function (): void {
    $plugins = attributeParserTestPlugins("#[Before]\n    #[After]");

    expect($plugins)->toHaveCount(2)
        ->and($plugins[0]->sortOrder)->toBe(0)
        ->and($plugins[0]->sortOrderKnown)->toBeTrue()
        ->and($plugins[1]->sortOrder)->toBe(0)
        ->and($plugins[1]->sortOrderKnown)->toBeTrue();
});

/**
 * Index the middleware of modules built from the given source files.
 *
 * @param array<string, array{namespace: string, files: array<string, string>}> $modules module name => namespace and file name => source
 * @return list<MiddlewareEntry>
 */
function attributeParserTestMiddleware(
    array $modules,
): array {
    $base = sys_get_temp_dir() . '/marko-middleware-test-' . bin2hex(random_bytes(8));
    $infos = [];
    $files = [];

    foreach ($modules as $name => $module) {
        $path = $base . '/' . str_replace('/', '-', $name);
        mkdir($path . '/src', 0777, true);

        foreach ($module['files'] as $fileName => $source) {
            $file = $path . '/src/' . $fileName . '.php';
            file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\n" . $source);
            $files[] = $file;
        }

        $infos[] = new ModuleInfo(name: $name, path: $path, namespace: $module['namespace']);
    }

    try {
        return new AttributeParser()->middleware($infos);
    } finally {
        foreach ($files as $file) {
            unlink($file);
        }

        foreach ($infos as $info) {
            rmdir($info->path . '/src');
            rmdir($info->path);
        }

        rmdir($base);
    }
}

it('lists a class that implements the middleware interface, also when no route uses it', function (): void {
    $entries = attributeParserTestMiddleware([
        'acme/web' => [
            'namespace' => 'Acme\Web',
            'files' => [
                'Throttle' => <<<'PHP'
                    namespace Acme\Web;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    class Throttle implements MiddlewareInterface {}
                    PHP,
            ],
        ],
    ]);

    expect($entries)->toHaveCount(1)
        ->and($entries[0])->toEqual(new MiddlewareEntry(class: 'Acme\Web\Throttle', module: 'acme/web'));
});

it('lists a class that inherits the interface from a class or an interface of another module', function (): void {
    $entries = attributeParserTestMiddleware([
        'acme/web' => [
            'namespace' => 'Acme\Web',
            'files' => [
                'FromClass' => <<<'PHP'
                    namespace Acme\Web;

                    use Acme\Base\BaseThrottle;

                    class FromClass extends BaseThrottle {}
                    PHP,
                'FromInterface' => <<<'PHP'
                    namespace Acme\Web;

                    use Acme\Base\Guard;

                    class FromInterface implements Guard {}
                    PHP,
                'Deep' => <<<'PHP'
                    namespace Acme\Web;

                    class Deep extends FromClass {}
                    PHP,
            ],
        ],
        'acme/base' => [
            'namespace' => 'Acme\Base',
            'files' => [
                'BaseThrottle' => <<<'PHP'
                    namespace Acme\Base;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    class BaseThrottle implements MiddlewareInterface {}
                    PHP,
                'Guard' => <<<'PHP'
                    namespace Acme\Base;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    interface Guard extends MiddlewareInterface {}
                    PHP,
            ],
        ],
    ]);

    expect(array_map(fn (MiddlewareEntry $entry): string => $entry->class . '@' . $entry->module, $entries))
        ->toEqualCanonicalizing([
            'Acme\Web\FromClass@acme/web',
            'Acme\Web\FromInterface@acme/web',
            'Acme\Web\Deep@acme/web',
            'Acme\Base\BaseThrottle@acme/base',
        ]);
});

it('leaves out abstract classes, interfaces and classes that are not middleware', function (): void {
    $entries = attributeParserTestMiddleware([
        'acme/web' => [
            'namespace' => 'Acme\Web',
            'files' => [
                'Real' => <<<'PHP'
                    namespace Acme\Web;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    class Real implements MiddlewareInterface {}
                    PHP,
                'Template' => <<<'PHP'
                    namespace Acme\Web;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    abstract class Template implements MiddlewareInterface {}
                    PHP,
                'Contract' => <<<'PHP'
                    namespace Acme\Web;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    interface Contract extends MiddlewareInterface {}
                    PHP,
                'Other' => <<<'PHP'
                    namespace Acme\Web;

                    class Other implements \Countable
                    {
                        public function count(): int
                        {
                            return 0;
                        }
                    }
                    PHP,
                'Foreign' => <<<'PHP'
                    namespace Elsewhere;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    class Foreign implements MiddlewareInterface {}
                    PHP,
                'Anonymous' => <<<'PHP'
                    namespace Acme\Web;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    $anonymous = new class implements MiddlewareInterface {};
                    PHP,
            ],
        ],
    ]);

    expect(array_map(fn (MiddlewareEntry $entry): string => $entry->class, $entries))
        ->toBe(['Acme\Web\Real']);
});

it('does not loop on a class that extends itself', function (): void {
    $entries = attributeParserTestMiddleware([
        'acme/web' => [
            'namespace' => 'Acme\Web',
            'files' => [
                'Loop' => <<<'PHP'
                    namespace Acme\Web;

                    class Loop extends Loop {}
                    PHP,
                'Ping' => <<<'PHP'
                    namespace Acme\Web;

                    class Ping extends Pong {}
                    PHP,
                'Pong' => <<<'PHP'
                    namespace Acme\Web;

                    class Pong extends Ping {}
                    PHP,
                'Real' => <<<'PHP'
                    namespace Acme\Web;

                    use Marko\Routing\Middleware\MiddlewareInterface;

                    class Real implements MiddlewareInterface {}
                    PHP,
            ],
        ],
    ]);

    expect(array_map(fn (MiddlewareEntry $entry): string => $entry->class, $entries))
        ->toBe(['Acme\Web\Real']);
});
