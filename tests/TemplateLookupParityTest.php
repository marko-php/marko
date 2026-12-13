<?php

declare(strict_types=1);

/*
 * The code index copies the matching and ranking rules of the module template
 * resolver (marko/codeindexer must not depend on marko/view). This compares the
 * two on real projects, booted through their module.php files.
 */

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Contract\IndexCacheInterface;
use Marko\CodeIndexer\Views\TemplateLookup;
use Marko\Core\Application;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;
use Marko\View\Exceptions\TemplateNotFoundException;
use Marko\View\Latte\LatteTemplatePrecompiler;
use Marko\View\Latte\LatteView;
use Marko\View\TemplatePrecompilerInterface;
use Marko\View\TemplateResolverInterface;
use Marko\View\ViewInterface;

/**
 * Build a project whose vendor/marko/* link to this monorepo (the packages
 * needed to boot and render with Latte), plus the given modules.
 *
 * @param array<string, array{name: string, files?: list<string>, require?: list<string>, templatesFor?: string, module?: array<string, mixed>}> $modules
 *   Keyed by the module directory below the project root. `files` lists template names;
 *   `.latte` is appended unless the name already ends in `.latte` or `.twig`.
 * @param list<string> $drivers The view driver packages to link
 * @param ?string $viewConfig The contents of the root config/view.php, written before the boot
 */
function tlParityProject(
    array $modules,
    array $drivers = ['view-latte'],
    ?string $viewConfig = null,
): string {
    $base = sys_get_temp_dir() . '/marko-template-parity-' . bin2hex(random_bytes(8));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach (['clock', 'config', 'core', 'routing', 'view', ...$drivers] as $package) {
        symlink(dirname(__DIR__) . "/packages/$package", "$base/vendor/marko/$package");
    }

    if ($viewConfig !== null) {
        file_put_contents("$base/config/view.php", $viewConfig);
    }

    foreach ($modules as $directory => $module) {
        $marko = ['module' => true];

        if (isset($module['templatesFor'])) {
            $marko['templates_for'] = $module['templatesFor'];
        }

        $composer = ['name' => $module['name'], 'extra' => ['marko' => $marko]];

        if (($module['require'] ?? []) !== []) {
            $composer['require'] = array_fill_keys($module['require'], '*');
        }

        mkdir("$base/$directory", 0755, true);
        file_put_contents("$base/$directory/composer.json", json_encode($composer));

        if (isset($module['module'])) {
            file_put_contents(
                "$base/$directory/module.php",
                '<?php return ' . var_export($module['module'], true) . ';',
            );
        }

        foreach ($module['files'] ?? [] as $template) {
            $file = preg_match('/\.(latte|twig)$/', $template) === 1 ? $template : "$template.latte";
            $path = "$base/$directory/resources/views/$file";

            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }

            file_put_contents($path, $module['name']);
        }
    }

    return $base;
}

function tlParityIndex(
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
function tlParityCleanup(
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
            tlParityCleanup("$path/$item");
        }
    }

    rmdir($path);
}

/**
 * @return array<string, array{modules: array<string, array<string, mixed>>, names: list<string>, missing: bool}>
 */
function tlParityCases(): array
{
    $blogEverywhere = [
        'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['page']],
        'modules/x/blog' => ['name' => 'x/blog', 'files' => ['page']],
        'app/blog' => ['name' => 'app/blog', 'files' => ['page']],
    ];
    $vendorPanel = ['name' => 'acme/panel', 'files' => ['page']];
    $twoBlogs = [
        'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['page']],
        'vendor/acme-labs/blog' => ['name' => 'acme-labs/blog', 'files' => ['page']],
    ];

    return [
        'app, modules and vendor with one short name' => [
            'modules' => $blogEverywhere,
            'names' => ['blog::page'],
            'missing' => false,
        ],
        'full name of the vendor package' => [
            'modules' => $blogEverywhere,
            'names' => ['acme/blog::page'],
            'missing' => false,
        ],
        'templates_for package next to its target' => [
            'modules' => [
                'vendor/acme/panel' => $vendorPanel,
                'vendor/acme/panel-latte' => [
                    'name' => 'acme/panel-latte',
                    'templatesFor' => 'acme/panel',
                    'files' => ['page'],
                ],
            ],
            'names' => ['panel::page'],
            'missing' => false,
        ],
        'app module supplying templates for a vendor package' => [
            'modules' => [
                'vendor/acme/panel' => $vendorPanel,
                'app/theme' => ['name' => 'app/theme', 'templatesFor' => 'acme/panel', 'files' => ['page']],
            ],
            'names' => ['panel::page', 'acme/panel::page'],
            'missing' => false,
        ],
        'two vendor packages with one short name' => [
            'modules' => $twoBlogs,
            'names' => ['blog::page'],
            'missing' => false,
        ],
        'two vendor packages where one requires the other' => [
            'modules' => [
                'vendor/acme/blog' => [...$twoBlogs['vendor/acme/blog'], 'require' => ['acme-labs/blog']],
                'vendor/acme-labs/blog' => $twoBlogs['vendor/acme-labs/blog'],
            ],
            'names' => ['blog::page'],
            'missing' => false,
        ],
        'two app modules supplying templates for one package, one after the other' => [
            'modules' => [
                'app/first' => [
                    'name' => 'app/first',
                    'templatesFor' => 'acme/panel',
                    'module' => ['sequence' => ['after' => ['app/second']]],
                    'files' => ['page'],
                ],
                'app/second' => ['name' => 'app/second', 'templatesFor' => 'acme/panel', 'files' => ['page']],
            ],
            'names' => ['panel::page'],
            'missing' => false,
        ],
        'plain name with a templates_for package that loads later' => [
            'modules' => [
                'vendor/acme/panel' => $vendorPanel,
                'vendor/acme/panel-latte' => [
                    'name' => 'acme/panel-latte',
                    'templatesFor' => 'acme/panel',
                    'require' => ['acme/panel'],
                    'files' => ['page'],
                ],
            ],
            'names' => ['page'],
            'missing' => false,
        ],
        'name only a module that is not the strongest has' => [
            'modules' => [
                'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['page', 'only-here']],
                'app/blog' => ['name' => 'app/blog', 'files' => ['page']],
            ],
            'names' => ['blog::only-here'],
            'missing' => false,
        ],
        'name nobody has' => [
            'modules' => $blogEverywhere,
            'names' => ['blog::nope'],
            'missing' => true,
        ],
    ];
}

afterEach(function (): void {
    foreach ($this->projects ?? [] as $project) {
        tlParityCleanup($project);
    }
});

it(
    'picks the same file as the module template resolver',
    function (array $modules, array $names, bool $missing): void {
        $base = $this->projects[] = tlParityProject($modules);
        $resolver = Application::boot($base)->container->get(TemplateResolverInterface::class);
        $templates = tlParityIndex($base)->getTemplates();

        foreach ($names as $name) {
            $found = new TemplateLookup()->find($templates, $name);

            try {
                $resolved = $resolver->resolve($name);
            } catch (TemplateNotFoundException) {
                $resolved = null;
            }

            if ($missing) {
                expect($resolved)->toBeNull()
                    ->and($found)->toBeEmpty();

                continue;
            }

            expect($resolved)->not->toBeNull()
                ->and($found)->not->toBeEmpty()
                ->and($found[0]->absolutePath)->toBe($resolved);
        }
    },
)->with(tlParityCases());

/**
 * The first file the lookup finds for each name equals the file the resolver renders.
 *
 * @param list<string> $names
 */
function tlParityExpectSamePick(
    string $base,
    array $names,
): void {
    $resolver = Application::boot($base)->container->get(TemplateResolverInterface::class);
    $templates = tlParityIndex($base)->getTemplates();

    foreach ($names as $name) {
        $found = new TemplateLookup()->find($templates, $name);

        expect($found)->not->toBeEmpty()
            ->and($found[0]->absolutePath)->toBe($resolver->resolve($name));
    }
}

it(
    'picks the file of the installed driver when the app has the template only for the other engine',
    function (): void {
        $base = $this->projects[] = tlParityProject([
            'app/web' => ['name' => 'app/web', 'files' => ['page.twig']],
            'vendor/acme/web' => ['name' => 'acme/web', 'files' => ['page.latte']],
        ]);

        tlParityExpectSamePick($base, ['web::page', 'page']);

        $found = new TemplateLookup()->find(tlParityIndex($base)->getTemplates(), 'app/web::page');

        expect($found)->toHaveCount(1)
            ->and($found[0]->extension)->toBe('twig');
    },
);

it('prefers the engine of the app over the module with the exact full name', function (): void {
    $base = $this->projects[] = tlParityProject([
        'vendor/acme/panel' => ['name' => 'acme/panel', 'files' => ['page.twig']],
        'vendor/acme/panel-latte' => [
            'name' => 'acme/panel-latte',
            'templatesFor' => 'acme/panel',
            'files' => ['page.latte'],
        ],
    ]);

    tlParityExpectSamePick($base, ['acme/panel::page']);
});

it('picks the same file as the resolver when both drivers are installed', function (?string $extension): void {
    $driverModule = [
        'name' => 'app/driver',
        'module' => [
            'bindings' => [
                ViewInterface::class => LatteView::class,
                TemplatePrecompilerInterface::class => LatteTemplatePrecompiler::class,
            ],
        ],
    ];

    $base = $this->projects[] = tlParityProject(
        [
            'app/driver' => $driverModule,
            'app/web' => ['name' => 'app/web', 'files' => ['one.twig', 'two.latte']],
            'vendor/acme/web' => ['name' => 'acme/web', 'files' => ['one.latte', 'two.twig']],
        ],
        ['view-latte', 'view-twig'],
        $extension === null ? null : "<?php return ['extension' => '$extension'];",
    );

    tlParityExpectSamePick($base, ['web::one', 'web::two']);
})->with([
    'no root config' => [null],
    'root config with .latte' => ['.latte'],
    'root config with .twig' => ['.twig'],
]);
