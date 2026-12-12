<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Contract\IndexCacheInterface;
use Marko\CodeIndexer\ValueObject\TranslationEntry;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;

/**
 * Write a lang file: an array is written as a literal, a string verbatim.
 *
 * @param array<string, mixed>|string $contents
 */
function translationIndexWrite(
    string $path,
    array|string $contents,
): void {
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents(
        $path,
        is_string($contents) ? $contents : '<?php return ' . var_export($contents, true) . ';',
    );
}

/**
 * Build a temporary project on disk.
 *
 * @param array<string, array{name: string, lang?: array<string, array<string, mixed>|string>, module?: array<string, mixed>}> $modules
 *   Keyed by the module directory below the project root (vendor/acme/blog, app/blog).
 *   `lang` maps a file below `lang/` (en/posts.php) to its contents.
 * @param array<string, array<string, mixed>|string> $project The project's own lang files, by file below `lang/`
 */
function translationIndexProject(
    array $modules = [],
    array $project = [],
): string {
    $base = sys_get_temp_dir() . '/marko-translation-index-' . bin2hex(random_bytes(8));

    mkdir($base, 0755, true);

    foreach ($modules as $directory => $module) {
        translationIndexWrite(
            "$base/$directory/composer.json",
            json_encode(['name' => $module['name'], 'extra' => ['marko' => ['module' => true]]]) ?: '',
        );

        if (isset($module['module'])) {
            translationIndexWrite(
                "$base/$directory/module.php",
                '<?php return ' . var_export($module['module'], true) . ';',
            );
        }

        foreach ($module['lang'] ?? [] as $file => $contents) {
            translationIndexWrite("$base/$directory/lang/$file", $contents);
        }
    }

    foreach ($project as $file => $contents) {
        translationIndexWrite("$base/lang/$file", $contents);
    }

    return $base;
}

/**
 * A cache wired by the real packages/codeindexer/module.php, with ProjectPaths at the project.
 */
function translationIndexCache(
    string $base,
): IndexCache {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ProjectPaths::class, new ProjectPaths($base));

    new BindingRegistry($container)->registerModule(new ManifestParser()->parse(dirname(__DIR__, 2)));

    $cache = $container->get(IndexCacheInterface::class);
    assert($cache instanceof IndexCache);

    return $cache;
}

/**
 * The references of the indexed entries of one locale, sorted.
 *
 * @return list<string>
 */
function translationIndexReferences(
    string $base,
    string $locale = 'en',
): array {
    $references = array_map(
        fn (TranslationEntry $entry): string => $entry->reference(),
        array_filter(
            translationIndexCache($base)->getTranslationKeys(),
            fn (TranslationEntry $entry): bool => $entry->locale === $locale,
        ),
    );

    sort($references);

    return $references;
}

/**
 * Each indexed entry of one locale as `reference => file below the project`, sorted.
 *
 * @return list<string>
 */
function translationIndexSources(
    string $base,
    string $locale = 'en',
): array {
    $sources = array_map(
        fn (TranslationEntry $entry): string => $entry->reference() . ' => ' . substr($entry->file, strlen($base) + 1),
        array_filter(
            translationIndexCache($base)->getTranslationKeys(),
            fn (TranslationEntry $entry): bool => $entry->locale === $locale,
        ),
    );

    sort($sources);

    return $sources;
}

function translationIndexCleanup(
    string $path,
): void {
    if (
        is_link($path)
        || is_file($path)
    ) {
        unlink($path);

        return;
    }

    if (!is_dir($path)) {
        return;
    }

    foreach (scandir($path) ?: [] as $item) {
        if (
            $item !== '.'
            && $item !== '..'
        ) {
            translationIndexCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Translation index', function (): void {
    beforeEach(function (): void {
        $this->projects = [];
    });

    afterEach(function (): void {
        foreach ($this->projects as $project) {
            translationIndexCleanup($project);
        }
    });

    it('indexes the lang folder of a module', function (): void {
        $base = $this->projects[] = translationIndexProject([
            'app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts.php' => ['title' => 'Posts']]],
        ]);

        expect(translationIndexReferences($base))->toBe(['blog::posts.title', 'posts.title']);
    });

    it('does not read resources/translations', function (): void {
        $base = $this->projects[] = translationIndexProject([
            'app/blog' => [
                'name' => 'app/blog',
                'lang' => ['en/posts.php' => ['title' => 'Posts']],
            ],
        ]);
        translationIndexWrite("$base/app/blog/resources/translations/en/old.php", ['title' => 'Old']);

        expect(translationIndexReferences($base))->toBe(['blog::posts.title', 'posts.title']);
    });

    it('keeps the entry of the file whose translation is used', function (): void {
        $base = $this->projects[] = translationIndexProject(
            [
                'vendor/acme/blog' => [
                    'name' => 'acme/blog',
                    'lang' => ['en/posts.php' => ['title' => 'V', 'app' => 'V', 'modules' => 'V', 'vendor' => 'V']],
                ],
                'modules/x/blog' => [
                    'name' => 'x/blog',
                    'lang' => ['en/posts.php' => ['title' => 'M', 'app' => 'M', 'modules' => 'M']],
                ],
                'app/blog' => [
                    'name' => 'app/blog',
                    'lang' => ['en/posts.php' => ['title' => 'A', 'app' => 'A']],
                ],
            ],
            ['en/posts.php' => ['title' => 'P']],
        );

        expect(translationIndexSources($base))->toBe([
            'blog::posts.app => app/blog/lang/en/posts.php',
            'blog::posts.modules => modules/x/blog/lang/en/posts.php',
            'blog::posts.title => app/blog/lang/en/posts.php',
            'blog::posts.vendor => vendor/acme/blog/lang/en/posts.php',
            'posts.app => app/blog/lang/en/posts.php',
            'posts.modules => modules/x/blog/lang/en/posts.php',
            'posts.title => lang/en/posts.php',
            'posts.vendor => vendor/acme/blog/lang/en/posts.php',
        ]);
    });

    it('keeps the module\'s file for a namespaced key the project also sets', function (): void {
        $base = $this->projects[] = translationIndexProject(
            ['app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts.php' => ['title' => 'A']]]],
            ['en/posts.php' => ['title' => 'P']],
        );

        expect(translationIndexSources($base))->toBe([
            'blog::posts.title => app/blog/lang/en/posts.php',
            'posts.title => lang/en/posts.php',
        ]);
    });

    it('merges modules that share a short name under one namespace', function (): void {
        $base = $this->projects[] = translationIndexProject([
            'vendor/acme/blog' => [
                'name' => 'acme/blog',
                'lang' => ['en/posts.php' => ['own' => 'V', 'shared' => 'V']],
            ],
            'app/blog' => [
                'name' => 'app/blog',
                'lang' => ['en/posts.php' => ['shared' => 'A']],
            ],
        ]);

        expect(translationIndexSources($base))->toBe([
            'blog::posts.own => vendor/acme/blog/lang/en/posts.php',
            'blog::posts.shared => app/blog/lang/en/posts.php',
            'posts.own => vendor/acme/blog/lang/en/posts.php',
            'posts.shared => app/blog/lang/en/posts.php',
        ]);
    });

    it('leaves out the translations of a disabled module', function (): void {
        $base = $this->projects[] = translationIndexProject([
            'app/blog' => [
                'name' => 'app/blog',
                'module' => ['enabled' => false],
                'lang' => ['en/posts.php' => ['title' => 'A']],
            ],
            'app/shop' => ['name' => 'app/shop', 'lang' => ['en/cart.php' => ['total' => 'S']]],
        ]);

        expect(translationIndexReferences($base))->toBe(['cart.total', 'shop::cart.total']);
    });

    it('lets a stronger string replace a weaker section, and a stronger section a weaker string', function (): void {
        $base = $this->projects[] = translationIndexProject(
            [
                'vendor/acme/blog' => [
                    'name' => 'acme/blog',
                    'lang' => [
                        'en/a.php' => ['menu' => ['home' => 'V']],
                        'en/b.php' => ['menu' => 'V'],
                        'en/c.php' => ['menu' => ['home' => 'V', 'about' => 'V']],
                    ],
                ],
                'app/blog' => ['name' => 'app/blog', 'lang' => ['en/c.php' => ['menu' => 'A']]],
            ],
            [
                'en/a.php' => ['menu' => 'P'],
                'en/b.php' => ['menu' => ['home' => 'P']],
                'en/c.php' => ['menu' => ['home' => 'P']],
            ],
        );

        $plain = array_values(
            array_filter(translationIndexSources($base), fn (string $source): bool => !str_contains($source, '::')),
        );

        expect($plain)
            ->toBe([
                'a.menu => lang/en/a.php',
                'b.menu.home => lang/en/b.php',
                'c.menu.about => vendor/acme/blog/lang/en/c.php',
                'c.menu.home => lang/en/c.php',
            ]);
    });

    it('keeps each locale apart', function (): void {
        $base = $this->projects[] = translationIndexProject(
            ['app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts.php' => ['title' => 'A']]]],
            ['es/posts.php' => ['title' => 'P']],
        );

        expect(translationIndexSources($base))->toBe([
            'blog::posts.title => app/blog/lang/en/posts.php',
            'posts.title => app/blog/lang/en/posts.php',
        ])->and(translationIndexSources($base, 'es'))->toBe(['posts.title => lang/es/posts.php']);
    });

    it('indexes integer keys and list items', function (): void {
        $base = $this->projects[] = translationIndexProject(project: [
            'en/lists.php' => <<<'PHP'
                <?php

                return [
                    'days' => ['Mon', 'Tue'],
                    'errors' => [404 => 'Not found', 'other' => 'Other'],
                    'mixed' => [5 => 'five', 'six', 'name' => 'n', 'seven'],
                    'numeric' => ['5' => 'five', 'six'],
                    'padded' => ['05' => 'a', 'b'],
                    'spread' => [...self::BASE, 'lost', 'kept' => 'k'],
                    'computed' => [self::KEY => 'x', 'lost', 'kept' => 'k'],
                ];
                PHP,
        ]);

        expect(translationIndexReferences($base))->toBe([
            'lists.computed.kept',
            'lists.days.0',
            'lists.days.1',
            'lists.errors.404',
            'lists.errors.other',
            'lists.mixed.5',
            'lists.mixed.6',
            'lists.mixed.7',
            'lists.mixed.name',
            'lists.numeric.5',
            'lists.numeric.6',
            'lists.padded.0',
            'lists.padded.05',
            'lists.spread.kept',
        ]);
    });

    it('skips a key that contains a dot', function (): void {
        $base = $this->projects[] = translationIndexProject(
            ['vendor/acme/blog' => ['name' => 'acme/blog', 'lang' => ['en/posts.php' => ['a' => ['b' => 'V']]]]],
            ['en/posts.php' => ['a.b' => 'P', 'c.d' => ['e' => 'P'], 'ok' => 'P']],
        );

        $plain = array_values(
            array_filter(translationIndexSources($base), fn (string $source): bool => !str_contains($source, '::')),
        );

        expect($plain)->toBe([
            'posts.a.b => vendor/acme/blog/lang/en/posts.php',
            'posts.ok => lang/en/posts.php',
        ]);
    });

    it('rebuilds the index when a lang file changes', function (string $file): void {
        $base = $this->projects[] = translationIndexProject(
            ['app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts.php' => ['title' => 'A']]]],
            ['en/shop.php' => ['total' => 'P']],
        );

        expect(translationIndexReferences($base))->toContain('posts.title');

        translationIndexWrite("$base/$file", ['changed' => 'X']);
        touch("$base/$file", filemtime("$base/.marko/index.cache") + 10);

        expect(translationIndexReferences($base))->toContain(basename($file, '.php') . '.changed');
    })->with([
        'a module\'s file' => ['app/blog/lang/en/posts.php'],
        'the project\'s file' => ['lang/en/shop.php'],
    ]);

    it('rebuilds the index when a lang file of the project is deleted', function (): void {
        $base = $this->projects[] = translationIndexProject(project: [
            'en/posts.php' => ['title' => 'P'],
            'en/shop.php' => ['total' => 'P'],
        ]);

        expect(translationIndexReferences($base))->toBe(['posts.title', 'shop.total']);

        unlink("$base/lang/en/shop.php");

        expect(translationIndexReferences($base))->toBe(['posts.title']);
    });

    it('rebuilds an index written before lang folders were read', function (): void {
        $base = $this->projects[] = translationIndexProject(
            ['app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts.php' => ['title' => 'A']]]],
        );

        translationIndexCache($base)->build();

        $payload = unserialize((string) file_get_contents("$base/.marko/index.cache"));
        $payload['format'] = 3;
        unset($payload['translationKeys']);
        file_put_contents("$base/.marko/index.cache", serialize($payload));

        expect(translationIndexReferences($base))->toBe(['blog::posts.title', 'posts.title']);
    });

    it('indexes the project\'s lang folder', function (): void {
        $base = $this->projects[] = translationIndexProject(project: ['en/posts.php' => ['intro' => 'Hello']]);

        $entries = translationIndexCache($base)->getTranslationKeys();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]->reference())->toBe('posts.intro')
            ->and($entries[0]->module)->toBe('project')
            ->and($entries[0]->file)->toBe("$base/lang/en/posts.php");
    });
});
