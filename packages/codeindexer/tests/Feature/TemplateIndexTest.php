<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Contract\IndexCacheInterface;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\CodeIndexer\ValueObject\TemplateEntry;
use Marko\CodeIndexer\Views\TemplateLookup;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;

/**
 * Build a temporary project on disk.
 *
 * @param array<string, array{name: string, files?: array<string, string>, require?: list<string>, templates_for?: mixed, module?: array<string, mixed>, composer?: array<string, mixed>, view_config?: string}> $modules
 *   Keyed by the module directory below the project root (vendor/acme/blog, app/blog).
 *   `files` maps a template file (post/show.latte) to its contents.
 *   `view_config` is the source of the module's config/view.php.
 */
function templateIndexProject(
    array $modules,
): string {
    $base = sys_get_temp_dir() . '/marko-template-index-' . bin2hex(random_bytes(8));

    mkdir($base, 0755, true);

    foreach ($modules as $directory => $module) {
        $marko = ['module' => true];

        if (array_key_exists('templates_for', $module)) {
            $marko['templates_for'] = $module['templates_for'];
        }

        $composer = ['name' => $module['name'], 'extra' => ['marko' => $marko]];

        if (($module['require'] ?? []) !== []) {
            $composer['require'] = array_fill_keys($module['require'], '*');
        }

        $composer = [...$composer, ...$module['composer'] ?? []];

        mkdir("$base/$directory", 0755, true);
        file_put_contents("$base/$directory/composer.json", json_encode($composer));

        if (isset($module['module'])) {
            file_put_contents(
                "$base/$directory/module.php",
                '<?php return ' . var_export($module['module'], true) . ';',
            );
        }

        if (isset($module['view_config'])) {
            mkdir("$base/$directory/config", 0755, true);
            file_put_contents("$base/$directory/config/view.php", $module['view_config']);
        }

        foreach ($module['files'] ?? [] as $file => $contents) {
            $path = "$base/$directory/resources/views/$file";

            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }

            file_put_contents($path, $contents);
        }
    }

    return $base;
}

/**
 * A container wired by the real packages/codeindexer/module.php, with ProjectPaths at the project.
 */
function templateIndexContainer(
    string $base,
): Container {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ProjectPaths::class, new ProjectPaths($base));

    new BindingRegistry($container)->registerModule(new ManifestParser()->parse(dirname(__DIR__, 2)));

    return $container;
}

function templateIndexCache(
    string $base,
): IndexCache {
    $cache = templateIndexContainer($base)->get(IndexCacheInterface::class);
    assert($cache instanceof IndexCache);

    return $cache;
}

/**
 * The module of each indexed template, in index order (strongest module first).
 *
 * @return list<string>
 */
function templateIndexModuleNames(
    string $base,
): array {
    return array_map(
        fn (TemplateEntry $entry): string => $entry->moduleName,
        templateIndexCache($base)->getTemplates(),
    );
}

/**
 * The source of a config/view.php that sets the view extension.
 */
function templateIndexViewConfig(
    string $extension,
): string {
    return '<?php return ' . var_export(['extension' => $extension], true) . ';';
}

/**
 * A view driver module as its package ships it: a module whose config/view.php sets the extension.
 * Written as a small folder of its own, never linked to a package of this repository.
 *
 * @param array<string, mixed> $extra
 * @return array<string, mixed>
 */
function templateIndexDriver(
    string $name,
    string $extension,
    array $extra = [],
): array {
    return [...$extra, 'name' => $name, 'view_config' => templateIndexViewConfig($extension)];
}

/**
 * Write the project's root config/view.php.
 */
function templateIndexRootViewConfig(
    string $base,
    string $source,
): void {
    if (!is_dir("$base/config")) {
        mkdir("$base/config", 0755, true);
    }

    file_put_contents("$base/config/view.php", $source);
}

/**
 * The weak-module layout: the file of the wanted engine is only in the weak vendor
 * module, the file of the other engine only in the strong app module, name web::page.
 * The unchanged lookup always returns the app's file, whatever the directory order.
 *
 * @return array<string, array<string, mixed>>
 */
function templateIndexWeakLayout(
    string $wanted,
): array {
    $other = $wanted === 'latte' ? 'twig' : 'latte';

    return [
        'vendor/acme/web' => ['name' => 'acme/web', 'files' => ["page.$wanted" => 'WANTED']],
        'app/web' => ['name' => 'app/web', 'files' => ["page.$other" => 'OTHER']],
    ];
}

/**
 * The files the lookup finds for a template name, relative to the project, best first.
 *
 * @return list<string>
 */
function templateIndexFound(
    string $base,
    string $template,
): array {
    return array_map(
        fn (TemplateEntry $entry): string => substr($entry->absolutePath, strlen($base) + 1),
        new TemplateLookup()->find(templateIndexCache($base)->getTemplates(), $template),
    );
}

/**
 * Remove a project directory.
 */
function templateIndexCleanup(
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
            templateIndexCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Template index', function (): void {
    beforeEach(function (): void {
        $this->projects = [];
    });

    afterEach(function (): void {
        foreach ($this->projects as $project) {
            templateIndexCleanup($project);
        }
    });

    it('ignores a templates_for value that is not a string', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'app/web' => ['name' => 'app/web', 'templates_for' => 123, 'files' => ['page.latte' => 'WEB']],
        ]);

        $entries = templateIndexCache($base)->getTemplates();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]->templatesFor)->toBeNull()
            ->and($entries[0]->matches('123::page'))->toBeFalse()
            ->and($entries[0]->matches('web::page'))->toBeTrue();
    });

    it('indexes the source and templates_for of a module from its composer.json', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'vendor/acme/panel-latte' => [
                'name' => 'acme/panel-latte',
                'templates_for' => 'acme/panel',
                'require' => ['acme/panel'],
                'files' => ['page.latte' => 'VENDOR'],
            ],
            'modules/x/blog' => ['name' => 'x/blog', 'files' => ['page.latte' => 'MODULES']],
            'app/web' => ['name' => 'app/web', 'files' => ['page.latte' => 'APP']],
        ]);

        $cache = templateIndexCache($base);
        $entries = [];

        foreach ($cache->getTemplates() as $entry) {
            $entries[$entry->moduleName] = $entry;
        }

        $modules = [];

        foreach ($cache->getModules() as $module) {
            $modules[$module->name] = $module;
        }

        expect($entries['acme/panel-latte']->source)->toBe('vendor')
            ->and($entries['acme/panel-latte']->templatesFor)->toBe('acme/panel')
            ->and($entries['x/blog']->source)->toBe('modules')
            ->and($entries['x/blog']->templatesFor)->toBeNull()
            ->and($entries['app/web']->source)->toBe('app')
            ->and($modules['acme/panel-latte']->require)->toBe(['acme/panel' => '*'])
            ->and($modules['acme/panel-latte']->templatesFor)->toBe('acme/panel')
            ->and($modules['app/web']->source)->toBe('app');
    });

    it('finds the app template before the modules and vendor templates with the same short name', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['page.latte' => 'VENDOR']],
            'modules/x/blog' => ['name' => 'x/blog', 'files' => ['page.latte' => 'MODULES']],
            'app/blog' => ['name' => 'app/blog', 'files' => ['page.latte' => 'APP']],
        ]);

        $found = new TemplateLookup()->find(templateIndexCache($base)->getTemplates(), 'blog::page');

        expect(array_map(fn (TemplateEntry $entry): string => $entry->moduleName, $found))
            ->toBe(['app/blog', 'x/blog', 'acme/blog']);
    });

    it('finds the template of the later loaded module first within one source', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'vendor/acme/blog' => [
                'name' => 'acme/blog',
                'require' => ['acme-labs/blog'],
                'files' => ['page.latte' => 'ACME'],
            ],
            'vendor/acme-labs/blog' => ['name' => 'acme-labs/blog', 'files' => ['page.latte' => 'LABS']],
        ]);

        $found = new TemplateLookup()->find(templateIndexCache($base)->getTemplates(), 'blog::page');

        expect(array_map(fn (TemplateEntry $entry): string => $entry->moduleName, $found))
            ->toBe(['acme/blog', 'acme-labs/blog']);
    });

    it('leaves out the templates of a disabled module', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'app/blog' => [
                'name' => 'app/blog',
                'module' => ['enabled' => false],
                'files' => ['page.latte' => 'DISABLED'],
            ],
            'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['page.latte' => 'VENDOR']],
        ]);

        $cache = templateIndexCache($base);

        expect(array_map(fn (TemplateEntry $entry): string => $entry->moduleName, $cache->getTemplates()))
            ->toBe(['acme/blog'])
            ->and(array_map(fn (ModuleInfo $module): string => $module->name, $cache->getModules()))
            ->toContain('app/blog');
    });

    describe('keeps indexing templates when the module dependencies cannot be resolved', function (): void {
        it('with a circular dependency', function (): void {
            $base = $this->projects[] = templateIndexProject([
                'vendor/acme/a' => ['name' => 'acme/a', 'require' => ['acme/b'], 'files' => ['page.latte' => 'A']],
                'vendor/acme/b' => ['name' => 'acme/b', 'require' => ['acme/a'], 'files' => ['page.latte' => 'B']],
            ]);

            expect(templateIndexModuleNames($base))->toBe(['acme/b', 'acme/a']);
        });

        it('with a module that requires a disabled module', function (): void {
            $base = $this->projects[] = templateIndexProject([
                'vendor/acme/a' => ['name' => 'acme/a', 'files' => ['page.latte' => 'A']],
                'vendor/acme/b' => [
                    'name' => 'acme/b',
                    'module' => ['enabled' => false],
                    'files' => ['page.latte' => 'B'],
                ],
                'app/web' => ['name' => 'app/web', 'require' => ['acme/b'], 'files' => ['page.latte' => 'WEB']],
            ]);

            expect(templateIndexModuleNames($base))->toBe(['app/web', 'acme/a']);
        });

        it('with an ordering deadlock', function (): void {
            $base = $this->projects[] = templateIndexProject([
                'vendor/acme/a' => [
                    'name' => 'acme/a',
                    'module' => ['sequence' => ['after' => ['acme/b']]],
                    'files' => ['page.latte' => 'A'],
                ],
                'vendor/acme/b' => [
                    'name' => 'acme/b',
                    'module' => ['sequence' => ['after' => ['acme/a']]],
                    'files' => ['page.latte' => 'B'],
                ],
            ]);

            expect(templateIndexModuleNames($base))->toBe(['acme/b', 'acme/a']);
        });

        it('and still leaves out a disabled module', function (): void {
            $base = $this->projects[] = templateIndexProject([
                'vendor/acme/a' => ['name' => 'acme/a', 'require' => ['acme/b'], 'files' => ['page.latte' => 'A']],
                'vendor/acme/b' => ['name' => 'acme/b', 'require' => ['acme/a'], 'files' => ['page.latte' => 'B']],
                'app/off' => [
                    'name' => 'app/off',
                    'module' => ['enabled' => false],
                    'files' => ['page.latte' => 'OFF'],
                ],
            ]);

            expect(templateIndexModuleNames($base))->toBe(['acme/b', 'acme/a']);
        });
    });

    describe('ignores malformed module values', function (): void {
        it('in a sequence that is not an array', function (): void {
            $base = $this->projects[] = templateIndexProject([
                'app/web' => ['name' => 'app/web', 'module' => ['sequence' => 'nope'], 'files' => ['page.latte' => 'W']],
            ]);

            expect(templateIndexModuleNames($base))->toBe(['app/web']);
        });

        it('in an after list that is not an array', function (): void {
            $base = $this->projects[] = templateIndexProject([
                'app/web' => [
                    'name' => 'app/web',
                    'module' => ['sequence' => ['after' => 'acme/a', 'before' => 'acme/a']],
                    'files' => ['page.latte' => 'W'],
                ],
            ]);

            expect(templateIndexModuleNames($base))->toBe(['app/web']);
        });

        it('in sequence names that are not strings', function (): void {
            $base = $this->projects[] = templateIndexProject([
                'app/web' => [
                    'name' => 'app/web',
                    'module' => ['sequence' => ['after' => [1, null, ['x']], 'before' => [true]]],
                    'files' => ['page.latte' => 'W'],
                ],
            ]);

            expect(templateIndexModuleNames($base))->toBe(['app/web']);
        });

        it('in a composer require that is not an array', function (): void {
            $base = $this->projects[] = templateIndexProject([
                'app/web' => ['name' => 'app/web', 'composer' => ['require' => 'nope'], 'files' => ['page.latte' => 'W']],
            ]);

            expect(templateIndexModuleNames($base))->toBe(['app/web']);
        });
    });

    it('rebuilds the index when the module.php of an app module is edited', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'app/blog' => [
                'name' => 'app/blog',
                'module' => ['enabled' => true],
                'files' => ['page.latte' => 'APP'],
            ],
        ]);

        expect(templateIndexCache($base)->getTemplates())->toHaveCount(1);

        file_put_contents("$base/app/blog/module.php", "<?php return ['enabled' => false];");
        touch("$base/app/blog/module.php", filemtime("$base/.marko/index.cache") + 10);

        expect(templateIndexCache($base)->getTemplates())->toBeEmpty();
    });

    it('rebuilds an index written in an older format', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'app/blog' => ['name' => 'app/blog', 'files' => ['page.latte' => 'APP']],
        ]);

        templateIndexCache($base)->build();

        $payload = unserialize((string) file_get_contents("$base/.marko/index.cache"));
        unset($payload['format']);
        $payload['templates'] = [];
        file_put_contents("$base/.marko/index.cache", serialize($payload));

        $entries = templateIndexCache($base)->getTemplates();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]->source)->toBe('app');
    });

    it('finds the template of the installed view engine first', function (): void {
        $files = ['page.latte' => 'LATTE', 'page.twig' => 'TWIG'];
        $latte = $this->projects[] = templateIndexProject([
            'app/web' => ['name' => 'app/web', 'files' => $files],
            'vendor/marko/view-latte' => templateIndexDriver('marko/view-latte', '.latte'),
        ]);
        $twig = $this->projects[] = templateIndexProject([
            'app/web' => ['name' => 'app/web', 'files' => $files],
            'vendor/marko/view-twig' => templateIndexDriver('marko/view-twig', '.twig'),
        ]);

        expect(templateIndexFound($latte, 'web::page'))->toBe([
            'app/web/resources/views/page.latte',
            'app/web/resources/views/page.twig',
        ])->and(templateIndexFound($twig, 'web::page'))->toBe([
            'app/web/resources/views/page.twig',
            'app/web/resources/views/page.latte',
        ]);
    });

    it('keeps app over modules over vendor within the engine of the app', function (): void {
        $files = ['page.latte' => 'LATTE', 'page.twig' => 'TWIG'];
        $base = $this->projects[] = templateIndexProject([
            'vendor/acme/web' => ['name' => 'acme/web', 'files' => $files],
            'modules/x/web' => ['name' => 'x/web', 'files' => $files],
            'app/web' => ['name' => 'app/web', 'files' => $files],
            'vendor/marko/view-twig' => templateIndexDriver('marko/view-twig', '.twig'),
        ]);

        expect(templateIndexFound($base, 'web::page'))->toBe([
            'app/web/resources/views/page.twig',
            'modules/x/web/resources/views/page.twig',
            'vendor/acme/web/resources/views/page.twig',
            'app/web/resources/views/page.latte',
            'modules/x/web/resources/views/page.latte',
            'vendor/acme/web/resources/views/page.latte',
        ]);
    });

    it('prefers the extension in the root config over the one of a driver', function (): void {
        $base = $this->projects[] = templateIndexProject([
            ...templateIndexWeakLayout('latte'),
            'vendor/marko/view-twig' => templateIndexDriver('marko/view-twig', '.twig'),
        ]);
        templateIndexRootViewConfig($base, templateIndexViewConfig('.latte'));

        expect(templateIndexFound($base, 'web::page')[0])->toBe('vendor/acme/web/resources/views/page.latte');
    });

    it('uses the extension of the driver when the root config value is not a literal', function (): void {
        $base = $this->projects[] = templateIndexProject([
            ...templateIndexWeakLayout('latte'),
            'vendor/marko/view-latte' => templateIndexDriver('marko/view-latte', '.latte'),
        ]);
        templateIndexRootViewConfig($base, "<?php return ['extension' => getenv('X') ?: '.latte'];");

        expect(templateIndexFound($base, 'web::page')[0])->toBe('vendor/acme/web/resources/views/page.latte');
    });

    it('rebuilds an index written before templates knew their engine', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'app/web' => ['name' => 'app/web', 'files' => ['page.latte' => 'LATTE']],
            'vendor/marko/view-latte' => templateIndexDriver('marko/view-latte', '.latte'),
        ]);

        templateIndexCache($base)->build();

        $payload = unserialize((string) file_get_contents("$base/.marko/index.cache"));
        $payload['format'] = 4;
        $payload['templates'] = array_map(
            fn (TemplateEntry $entry): TemplateEntry => new TemplateEntry(
                $entry->moduleName,
                $entry->templateName,
                $entry->absolutePath,
                $entry->extension,
                $entry->templatesFor,
                $entry->source,
            ),
            $payload['templates'],
        );
        file_put_contents("$base/.marko/index.cache", serialize($payload));

        $entries = templateIndexCache($base)->getTemplates();

        expect($entries)->toHaveCount(1)
            ->and($entries[0]->usesAppEngine)->toBeTrue();
    });

    it('rebuilds the index when the view extension in the root config changes', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'app/web' => ['name' => 'app/web', 'files' => ['page.latte' => 'LATTE', 'page.twig' => 'TWIG']],
        ]);
        templateIndexRootViewConfig($base, templateIndexViewConfig('.latte'));

        expect(templateIndexFound($base, 'web::page')[0])->toBe('app/web/resources/views/page.latte');

        templateIndexRootViewConfig($base, templateIndexViewConfig('.twig'));
        touch("$base/config/view.php", filemtime("$base/.marko/index.cache") + 10);

        expect(templateIndexFound($base, 'web::page')[0])->toBe('app/web/resources/views/page.twig');
    });

    it('prefers no engine when no view driver is installed', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'app/web' => ['name' => 'app/web', 'files' => ['page.twig' => 'TWIG']],
            'vendor/acme/web' => ['name' => 'acme/web', 'files' => ['page.latte' => 'LATTE']],
        ]);

        expect(templateIndexFound($base, 'web::page'))->toBe([
            'app/web/resources/views/page.twig',
            'vendor/acme/web/resources/views/page.latte',
        ]);
    });

    it('still finds a template that exists only for the other engine', function (): void {
        $base = $this->projects[] = templateIndexProject([
            'app/web' => ['name' => 'app/web', 'files' => ['page.twig' => 'TWIG']],
            'vendor/marko/view-latte' => templateIndexDriver('marko/view-latte', '.latte'),
        ]);

        expect(templateIndexFound($base, 'web::page'))->toBe(['app/web/resources/views/page.twig']);
    });

    it('ignores the view driver of a disabled module', function (): void {
        $base = $this->projects[] = templateIndexProject([
            ...templateIndexWeakLayout('latte'),
            'vendor/marko/view-latte' => templateIndexDriver('marko/view-latte', '.latte'),
            'modules/x/view-twig' => templateIndexDriver('x/view-twig', '.twig', ['module' => ['enabled' => false]]),
        ]);

        expect(templateIndexFound($base, 'web::page')[0])->toBe('vendor/acme/web/resources/views/page.latte');
    });
});
