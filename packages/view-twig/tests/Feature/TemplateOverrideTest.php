<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Core\Command\Input;
use Marko\Core\Command\Output;
use Marko\View\ViewInterface;

/**
 * Build a project whose vendor/marko/* link to this monorepo (the packages
 * needed to boot and render with Twig), plus the given modules.
 *
 * @param array<string, array{name: string, files?: array<string, string>, require?: list<string>, templatesFor?: string}> $modules
 *   Keyed by the module directory below the project root (vendor/acme/blog,
 *   modules/x/blog, app/blog). `files` maps a template name (post/show) to its contents.
 * @param list<string> $extraPackages Further monorepo packages to link into vendor/marko
 */
function twigOverrideProject(
    array $modules,
    bool $autoRefresh = true,
    array $extraPackages = [],
): string {
    $root = dirname(__DIR__, 4);
    $base = sys_get_temp_dir() . '/marko-twig-override-' . bin2hex(random_bytes(6));

    mkdir("$base/vendor/marko", 0755, true);
    mkdir("$base/config", 0755, true);

    foreach ([...['clock', 'config', 'core', 'routing', 'view', 'view-twig'], ...$extraPackages] as $package) {
        symlink("$root/packages/$package", "$base/vendor/marko/$package");
    }

    foreach ($modules as $directory => $module) {
        twigOverrideWriteModule($base, $directory, $module);
    }

    if (!$autoRefresh) {
        file_put_contents("$base/config/view.php", "<?php\n\nreturn ['auto_refresh' => false];\n");
    }

    return $base;
}

/**
 * @param array{name: string, files?: array<string, string>, require?: list<string>, templatesFor?: string} $module
 */
function twigOverrideWriteModule(
    string $base,
    string $directory,
    array $module,
): void {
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

    foreach ($module['files'] ?? [] as $template => $contents) {
        twigOverrideWriteTemplate($base, $directory, $template, $contents);
    }
}

function twigOverrideWriteTemplate(
    string $base,
    string $directory,
    string $template,
    string $contents,
): void {
    $path = "$base/$directory/resources/views/$template.twig";

    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, $contents);
}

/**
 * Boot the project through its real module.php files and render a template.
 */
function twigOverrideRender(
    string $base,
    string $template,
): string {
    $app = Application::boot($base);

    return trim($app->container->get(ViewInterface::class)->renderToString($template));
}

/**
 * Remove a project. Symlinks are unlinked, never followed into packages/.
 */
function twigOverrideCleanup(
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
            twigOverrideCleanup("$path/$item");
        }
    }

    rmdir($path);
}

describe('Twig template overrides', function (): void {
    beforeEach(function (): void {
        $this->projects = [];
    });

    afterEach(function (): void {
        foreach ($this->projects as $project) {
            twigOverrideCleanup($project);
        }
    });

    it('renders the app template instead of a vendor template of the same module name', function (): void {
        $base = $this->projects[] = twigOverrideProject([
            'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['post/show' => 'VENDOR-SHOW']],
            'app/blog' => ['name' => 'app/blog', 'files' => ['post/show' => 'APP-SHOW']],
        ]);

        expect(twigOverrideRender($base, 'blog::post/show'))->toBe('APP-SHOW');
    });

    it('renders a template from modules/ instead of one from vendor/', function (): void {
        $base = $this->projects[] = twigOverrideProject([
            'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['post/show' => 'VENDOR-SHOW']],
            'modules/x/blog' => ['name' => 'x/blog', 'files' => ['post/show' => 'MODULES-SHOW']],
        ]);

        expect(twigOverrideRender($base, 'blog::post/show'))->toBe('MODULES-SHOW');
    });

    it('uses the app\'s partial when a vendor template includes it', function (): void {
        $base = $this->projects[] = twigOverrideProject([
            'vendor/acme/blog' => [
                'name' => 'acme/blog',
                'files' => [
                    'post/list' => "<ul>{% include 'blog::part/item' %}</ul>",
                    'part/item' => 'VENDOR-ITEM',
                ],
            ],
            'app/blog' => ['name' => 'app/blog', 'files' => ['part/item' => 'APP-ITEM']],
        ]);

        expect(twigOverrideRender($base, 'blog::post/list'))->toBe('<ul>APP-ITEM</ul>');
    });

    it('uses the app\'s layout when a vendor template extends it', function (): void {
        $base = $this->projects[] = twigOverrideProject([
            'vendor/acme/blog' => [
                'name' => 'acme/blog',
                'files' => [
                    'post/page' => "{% extends 'blog::layout/base' %}{% block content %}VENDOR-PAGE{% endblock %}",
                    'layout/base' => '<vendor-layout>{% block content %}{% endblock %}</vendor-layout>',
                ],
            ],
            'app/blog' => [
                'name' => 'app/blog',
                'files' => ['layout/base' => '<app-layout>{% block content %}{% endblock %}</app-layout>'],
            ],
        ]);

        expect(twigOverrideRender($base, 'blog::post/page'))->toBe('<app-layout>VENDOR-PAGE</app-layout>');
    });

    it('renders the vendor template when it is named with its full module name', function (): void {
        $base = $this->projects[] = twigOverrideProject([
            'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['post/show' => 'VENDOR-SHOW']],
            'app/blog' => ['name' => 'app/blog', 'files' => ['post/show' => 'APP-SHOW']],
        ]);

        expect(twigOverrideRender($base, 'acme/blog::post/show'))->toBe('VENDOR-SHOW');
    });

    it('lets an override extend the original by its full module name', function (): void {
        $base = $this->projects[] = twigOverrideProject([
            'vendor/acme/blog' => [
                'name' => 'acme/blog',
                'files' => ['layout/base' => '<vendor-layout>{% block head %}{% endblock %}</vendor-layout>'],
            ],
            'app/blog' => [
                'name' => 'app/blog',
                'files' => [
                    'layout/base' => "{% extends 'acme/blog::layout/base' %}{% block head %}APP-HEAD{% endblock %}",
                ],
            ],
        ]);

        expect(twigOverrideRender($base, 'blog::layout/base'))->toBe('<vendor-layout>APP-HEAD</vendor-layout>');
    });

    it('renders an app override that uses templates_for and requires the sibling package', function (): void {
        $rendered = [];

        foreach ([['acme/panel-twig'], ['acme/panel'], []] as $require) {
            $base = $this->projects[] = twigOverrideProject([
                'vendor/acme/panel' => ['name' => 'acme/panel'],
                'vendor/acme/panel-twig' => [
                    'name' => 'acme/panel-twig',
                    'templatesFor' => 'acme/panel',
                    'require' => ['acme/panel'],
                    'files' => ['dashboard' => 'SIBLING-DASH'],
                ],
                'app/theme' => [
                    'name' => 'app/theme',
                    'templatesFor' => 'acme/panel',
                    'require' => $require,
                    'files' => ['dashboard' => 'APP-DASH'],
                ],
            ]);

            $rendered['requires ' . implode(',', $require)] = twigOverrideRender($base, 'panel::dashboard');
        }

        expect($rendered)->toBe([
            'requires acme/panel-twig' => 'APP-DASH',
            'requires acme/panel' => 'APP-DASH',
            'requires ' => 'APP-DASH',
        ]);
    });

    it(
        'renders an app override that uses templates_for when the parent package ships the same template',
        function (): void {
            $rendered = [];

            foreach ([['acme/panel-twig'], ['acme/panel'], []] as $require) {
                $base = $this->projects[] = twigOverrideProject([
                    'vendor/acme/panel' => ['name' => 'acme/panel', 'files' => ['dashboard' => 'PARENT-DASH']],
                    'vendor/acme/panel-twig' => [
                        'name' => 'acme/panel-twig',
                        'templatesFor' => 'acme/panel',
                        'require' => ['acme/panel'],
                        'files' => ['dashboard' => 'SIBLING-DASH'],
                    ],
                    'app/theme' => [
                        'name' => 'app/theme',
                        'templatesFor' => 'acme/panel',
                        'require' => $require,
                        'files' => ['dashboard' => 'APP-DASH'],
                    ],
                ]);

                $rendered['requires ' . implode(',', $require)] = twigOverrideRender($base, 'panel::dashboard');
            }

            expect($rendered)->toBe([
                'requires acme/panel-twig' => 'APP-DASH',
                'requires acme/panel' => 'APP-DASH',
                'requires ' => 'APP-DASH',
            ]);
        },
    );

    it('picks up an added and a removed override with auto_refresh off and a warm view cache', function (): void {
        $base = $this->projects[] = twigOverrideProject(
            [
                'vendor/acme/blog' => ['name' => 'acme/blog', 'files' => ['post/show' => 'VENDOR-SHOW']],
                'app/blog' => ['name' => 'app/blog'],
            ],
            autoRefresh: false,
        );

        $stream = fopen('php://memory', 'w+');
        $exitCode = Application::boot($base)->commandRunner->run(
            'view:cache',
            new Input(['marko', 'view:cache']),
            new Output($stream),
        );

        twigOverrideWriteTemplate($base, 'app/blog', 'post/show', 'APP-SHOW');
        $withOverride = twigOverrideRender($base, 'blog::post/show');

        unlink("$base/app/blog/resources/views/post/show.twig");
        $withoutOverride = twigOverrideRender($base, 'blog::post/show');

        expect($exitCode)->toBe(0)
            ->and($withOverride)->toBe('APP-SHOW')
            ->and($withoutOverride)->toBe('VENDOR-SHOW');
    });

    it('overrides an admin-panel template from app/admin-panel', function (): void {
        $base = $this->projects[] = twigOverrideProject(
            [
                'app/admin-panel' => [
                    'name' => 'app/admin-panel',
                    'files' => [
                        'dashboard/index' => "{% extends 'admin-panel::layout/base' %}{% block content %}APP-DASH{% endblock %}",
                    ],
                ],
            ],
            extraPackages: ['admin-panel-twig'],
        );

        $output = twigOverrideRender($base, 'admin-panel::dashboard/index');

        expect($output)
            ->toContain('APP-DASH')
            ->toContain('admin-layout')
            ->not->toContain('Welcome to the admin panel');
    });
});
