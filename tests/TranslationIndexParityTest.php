<?php

declare(strict_types=1);

/*
 * The code index copies the precedence rules of the translation loader
 * (marko/codeindexer must not depend on marko/translation-file). This compares
 * the two on real projects, booted through their module.php files. Every
 * fixture string is the path of its own file, so the translator names the file
 * it used.
 */

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Contract\IndexCacheInterface;
use Marko\CodeIndexer\ValueObject\TranslationEntry;
use Marko\Core\Application;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;
use Marko\Translation\Contracts\TranslatorInterface;
use Marko\Translation\Exceptions\MissingTranslationException;

/**
 * Write a lang file whose every `@` leaf becomes the path of the file below the project.
 *
 * @param array<string, mixed> $contents
 */
function tiParityLangFile(
    string $base,
    string $relative,
    array $contents,
): void {
    array_walk_recursive($contents, function (mixed &$leaf) use ($relative): void {
        $leaf = $relative;
    });

    if (!is_dir(dirname("$base/$relative"))) {
        mkdir(dirname("$base/$relative"), 0755, true);
    }

    file_put_contents("$base/$relative", '<?php return ' . var_export($contents, true) . ';');
}

/**
 * Build a project whose vendor/marko/* link to this monorepo (the packages
 * needed to boot with the translator), plus the given modules and lang files.
 *
 * @param array<string, array{name: string, lang?: array<string, array<string, mixed>>, require?: list<string>}> $modules
 *   Keyed by the module directory below the project root. `lang` maps `en/posts.php` to its array.
 * @param array<string, array<string, mixed>> $project The project's own lang files
 */
function tiParityProject(
    array $modules,
    array $project,
): string {
    $base = sys_get_temp_dir() . '/marko-translation-parity-' . bin2hex(random_bytes(8));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);
    file_put_contents("$base/config/translation.php", "<?php return ['locale' => 'en', 'fallback_locale' => 'en'];");

    foreach (['config', 'core', 'routing', 'translation', 'translation-file'] as $package) {
        symlink(dirname(__DIR__) . "/packages/$package", "$base/vendor/marko/$package");
    }

    foreach ($modules as $directory => $module) {
        $composer = ['name' => $module['name'], 'extra' => ['marko' => ['module' => true]]];

        if (($module['require'] ?? []) !== []) {
            $composer['require'] = array_fill_keys($module['require'], '*');
        }

        mkdir("$base/$directory", 0755, true);
        file_put_contents("$base/$directory/composer.json", json_encode($composer));

        foreach ($module['lang'] ?? [] as $file => $contents) {
            tiParityLangFile($base, "$directory/lang/$file", $contents);
        }
    }

    foreach ($project as $file => $contents) {
        tiParityLangFile($base, "lang/$file", $contents);
    }

    return $base;
}

function tiParityIndex(
    string $base,
): IndexCache {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ProjectPaths::class, new ProjectPaths($base));

    new BindingRegistry($container)->registerModule(
        new ManifestParser()->parse(dirname(__DIR__) . '/packages/codeindexer'),
    );

    $cache = $container->get(IndexCacheInterface::class);
    assert($cache instanceof IndexCache);

    return $cache;
}

/**
 * Remove a project. Symlinks are unlinked, never followed into packages/.
 */
function tiParityCleanup(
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
            tiParityCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * @return array<string, array{modules: array<string, array<string, mixed>>, project: array<string, array<string, mixed>>, keys: list<string>}>
 */
function tiParityCases(): array
{
    $sources = [
        'vendor/acme/blog' => [
            'name' => 'acme/blog',
            'lang' => ['en/posts.php' => ['title' => '@', 'app' => '@', 'modules' => '@', 'vendor' => '@']],
        ],
        'modules/x/blog' => [
            'name' => 'x/blog',
            'lang' => ['en/posts.php' => ['title' => '@', 'app' => '@', 'modules' => '@']],
        ],
        'app/blog' => [
            'name' => 'app/blog',
            'lang' => ['en/posts.php' => ['title' => '@', 'app' => '@']],
        ],
    ];

    return [
        'plain keys over four sources' => [
            'modules' => $sources,
            'project' => ['en/posts.php' => ['title' => '@']],
            'keys' => ['posts.title', 'posts.app', 'posts.modules', 'posts.vendor'],
        ],
        'namespaced keys with the project setting the plain key' => [
            'modules' => $sources,
            'project' => ['en/posts.php' => ['title' => '@']],
            'keys' => ['blog::posts.title', 'blog::posts.app', 'blog::posts.modules', 'blog::posts.vendor'],
        ],
        'two modules with one short name' => [
            'modules' => [
                'vendor/acme/blog' => [
                    'name' => 'acme/blog',
                    'lang' => ['en/posts.php' => ['first' => '@', 'shared' => '@']],
                ],
                'vendor/acme-labs/blog' => [
                    'name' => 'acme-labs/blog',
                    'lang' => ['en/posts.php' => ['second' => '@']],
                ],
                'app/blog' => ['name' => 'app/blog', 'lang' => ['en/posts.php' => ['shared' => '@']]],
            ],
            'project' => [],
            'keys' => ['blog::posts.first', 'blog::posts.second', 'blog::posts.shared', 'posts.shared'],
        ],
        'a string and a section replacing each other' => [
            'modules' => [
                'vendor/acme/blog' => [
                    'name' => 'acme/blog',
                    'lang' => ['en/a.php' => ['menu' => ['home' => '@']], 'en/b.php' => ['menu' => '@']],
                ],
            ],
            'project' => ['en/a.php' => ['menu' => '@'], 'en/b.php' => ['menu' => ['home' => '@']]],
            'keys' => ['a.menu', 'a.menu.home', 'b.menu', 'b.menu.home'],
        ],
        'a section kept below a string that a higher source replaced' => [
            'modules' => [
                'vendor/acme/blog' => [
                    'name' => 'acme/blog',
                    'lang' => ['en/c.php' => ['menu' => ['home' => '@', 'about' => '@']]],
                ],
                'app/blog' => ['name' => 'app/blog', 'lang' => ['en/c.php' => ['menu' => '@']]],
            ],
            'project' => ['en/c.php' => ['menu' => ['home' => '@']]],
            'keys' => ['c.menu', 'c.menu.home', 'c.menu.about'],
        ],
        'a vendor module that requires an app module' => [
            'modules' => [
                'vendor/acme/panel' => [
                    'name' => 'acme/panel',
                    'require' => ['app/theme'],
                    'lang' => ['en/ui.php' => ['title' => '@', 'own' => '@']],
                ],
                'app/theme' => ['name' => 'app/theme', 'lang' => ['en/ui.php' => ['title' => '@']]],
            ],
            'project' => [],
            'keys' => ['ui.title', 'ui.own', 'panel::ui.title', 'theme::ui.title'],
        ],
        'keys nobody has' => [
            'modules' => $sources,
            'project' => ['en/posts.php' => ['title' => '@']],
            'keys' => ['posts.nope', 'blog::posts.nope', 'nope.title'],
        ],
    ];
}

afterEach(function (): void {
    foreach ($this->projects ?? [] as $project) {
        tiParityCleanup($project);
    }
});

it(
    'picks the same file as the translation loader',
    function (array $modules, array $project, array $keys): void {
        $base = $this->projects[] = tiParityProject($modules, $project);
        $translator = Application::boot($base)->container->get(TranslatorInterface::class);
        $entries = tiParityIndex($base)->getTranslationKeys();
        $expected = [];
        $indexed = [];

        foreach ($keys as $key) {
            try {
                $expected[$key] = ["$base/{$translator->get($key)}"];
            } catch (MissingTranslationException) {
                $expected[$key] = [];
            }

            $indexed[$key] = array_values(array_map(
                fn (TranslationEntry $entry): string => $entry->file,
                array_filter(
                    $entries,
                    fn (TranslationEntry $entry): bool => $entry->locale === 'en'
                        && $entry->reference() === $key,
                ),
            ));
        }

        expect($indexed)->toBe($expected);
    },
)->with(tiParityCases());
