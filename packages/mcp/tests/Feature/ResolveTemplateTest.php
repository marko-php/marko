<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Mcp\Server\McpServer;
use Marko\Mcp\Tools\ToolDefinition;

require_once __DIR__ . '/../Helpers.php';

/** @var list<string> $resolveTemplateTestBases */
$GLOBALS['resolveTemplateTestBases'] = [];

afterEach(function (): void {
    foreach ($GLOBALS['resolveTemplateTestBases'] as $base) {
        resolveTemplateTestRemove($base);
    }

    $GLOBALS['resolveTemplateTestBases'] = [];
});

function resolveTemplateTestRemove(
    string $path,
): void {
    if (is_file($path)) {
        unlink($path);

        return;
    }

    foreach (scandir($path) ?: [] as $entry) {
        if (
            $entry !== '.'
            && $entry !== '..'
        ) {
            resolveTemplateTestRemove($path . '/' . $entry);
        }
    }

    rmdir($path);
}

/**
 * Write modules under a new temporary project and return the project path.
 *
 * @param array<string, array{name: string, templates: list<string>, templatesFor?: string, viewConfig?: string}> $modules
 *        Keyed by the folder under the project (app/web, vendor/acme/web); templates are file names under resources/views;
 *        viewConfig is the source of the module's config/view.php
 */
function resolveTemplateTestProject(
    array $modules = ['app/web' => ['name' => 'app/web', 'templates' => ['page.latte']]],
): string {
    $base = sys_get_temp_dir() . '/marko-mcp-resolve-template-' . bin2hex(random_bytes(8));
    $GLOBALS['resolveTemplateTestBases'][] = $base;

    foreach ($modules as $folder => $module) {
        $marko = ['module' => true];

        if (isset($module['templatesFor'])) {
            $marko['templates_for'] = $module['templatesFor'];
        }

        mkdir($base . '/' . $folder . '/resources/views', 0777, true);
        file_put_contents(
            $base . '/' . $folder . '/composer.json',
            json_encode(['name' => $module['name'], 'extra' => ['marko' => $marko]], JSON_THROW_ON_ERROR),
        );

        if (isset($module['viewConfig'])) {
            mkdir($base . '/' . $folder . '/config', 0777, true);
            file_put_contents($base . '/' . $folder . '/config/view.php', $module['viewConfig']);
        }

        foreach ($module['templates'] as $template) {
            file_put_contents($base . '/' . $folder . '/resources/views/' . $template, '');
        }
    }

    return $base;
}

function resolveTemplateTestTool(
    string $base,
): ToolDefinition {
    $container = bootMcpContainer();
    $container->instance(ProjectPaths::class, new ProjectPaths($base));

    return new ReflectionClass(McpServer::class)
        ->getProperty('tools')
        ->getValue($container->get(McpServer::class))['resolve_template'];
}

it('finds a template by its short name with the resolve_template tool', function (): void {
    $base = resolveTemplateTestProject();

    $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'web::page']);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'])->toStartWith('Template found: ')
        ->and($result['content'][0]['text'])->toContain('/app/web/resources/views/page.latte');
});

it('finds a template by its full module name with the resolve_template tool', function (): void {
    $base = resolveTemplateTestProject();

    $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'app/web::page']);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'])->toContain('/app/web/resources/views/page.latte');
});

it('finds a templates_for template by the name of its target module', function (): void {
    $base = resolveTemplateTestProject([
        'app/admin-panel-latte' => [
            'name' => 'app/admin-panel-latte',
            'templates' => ['dashboard.latte'],
            'templatesFor' => 'app/admin-panel',
        ],
    ]);

    $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'admin-panel::dashboard']);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'])->toContain('/app/admin-panel-latte/resources/views/dashboard.latte');
});

it('returns the app template when an app module overrides a package template', function (): void {
    $base = resolveTemplateTestProject([
        'vendor/acme/web' => ['name' => 'acme/web', 'templates' => ['page.latte']],
        'app/web' => ['name' => 'app/web', 'templates' => ['page.latte']],
    ]);

    $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'web::page']);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'])->toContain('/app/web/resources/views/page.latte')
        ->and($result['content'][0]['text'])->not->toContain('/vendor/');
});

it('lists the templates of a module given by its short name when the template is not found', function (): void {
    $base = resolveTemplateTestProject([
        'app/web' => ['name' => 'app/web', 'templates' => ['page.latte', 'home.latte']],
    ]);

    $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'web::missing']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('Template not found: web::missing')
        ->and($result['content'][0]['text'])->toContain('Available in module')
        ->and($result['content'][0]['text'])->toContain('page')
        ->and($result['content'][0]['text'])->toContain('home');
});

it(
    'lists the templates supplied for a module through templates_for when the template is not found',
    function (): void {
        $base = resolveTemplateTestProject([
            'app/admin-panel-latte' => [
                'name' => 'app/admin-panel-latte',
                'templates' => ['dashboard.latte'],
                'templatesFor' => 'app/admin-panel',
            ],
        ]);

        $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'admin-panel::missing']);

        expect($result['content'][0]['text'])->toBe(
            "Template not found: admin-panel::missing\nAvailable in module 'admin-panel': dashboard",
        );
    },
);

it('lists a template once when two modules supply it', function (): void {
    $base = resolveTemplateTestProject([
        'vendor/acme/web' => ['name' => 'acme/web', 'templates' => ['page.latte']],
        'app/web' => ['name' => 'app/web', 'templates' => ['page.latte']],
    ]);

    $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'web::missing']);

    expect($result['content'][0]['text'])->toBe(
        "Template not found: web::missing\nAvailable in module 'web': page",
    );
});

it('returns the template of the installed view engine', function (): void {
    $base = resolveTemplateTestProject([
        'vendor/marko/view-latte' => [
            'name' => 'marko/view-latte',
            'templates' => [],
            'viewConfig' => "<?php return ['extension' => '.latte'];",
        ],
        'vendor/acme/web' => ['name' => 'acme/web', 'templates' => ['page.latte']],
        'app/web' => ['name' => 'app/web', 'templates' => ['page.twig']],
    ]);

    $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'web::page']);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'])->toContain('/vendor/acme/web/resources/views/page.latte')
        ->and($result['content'][0]['text'])->not->toContain('page.twig');
});

it('lists a template once when it exists for two engines', function (): void {
    $base = resolveTemplateTestProject([
        'vendor/marko/view-latte' => [
            'name' => 'marko/view-latte',
            'templates' => [],
            'viewConfig' => "<?php return ['extension' => '.latte'];",
        ],
        'app/web' => ['name' => 'app/web', 'templates' => ['page.latte', 'page.twig']],
    ]);

    $result = resolveTemplateTestTool($base)->handler->handle(['template' => 'web::missing']);

    expect($result['content'][0]['text'])->toBe(
        "Template not found: web::missing\nAvailable in module 'web': page",
    );
});
