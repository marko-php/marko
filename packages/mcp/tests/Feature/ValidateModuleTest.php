<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Mcp\Server\McpServer;
use Marko\Mcp\Tools\ToolDefinition;

require_once __DIR__ . '/../Helpers.php';

/** @var list<string> $validateModuleTestBases */
$GLOBALS['validateModuleTestBases'] = [];

afterEach(function (): void {
    foreach ($GLOBALS['validateModuleTestBases'] as $base) {
        validateModuleTestRemove($base);
    }

    $GLOBALS['validateModuleTestBases'] = [];
});

function validateModuleTestRemove(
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
            validateModuleTestRemove($path . '/' . $entry);
        }
    }

    rmdir($path);
}

/**
 * Write modules with plugins under a new temporary project and return the project path.
 *
 * @param array<string, array{name: string, namespace: string, plugins: list<array{class: string, type: string, sortOrder?: int, attribute?: string, constant?: int, target?: string}>}> $modules
 *        Keyed by the folder under the project (app/web); each plugin hooks SessionConfig::driver().
 *        "attribute" replaces the generated attribute line, "constant" adds a SORT_ORDER constant to the class,
 *        "target" is the PHP source of the plugin target (default SessionConfig::class)
 */
function validateModuleTestProject(
    array $modules,
): string {
    $base = sys_get_temp_dir() . '/marko-mcp-validate-module-' . bin2hex(random_bytes(8));
    $GLOBALS['validateModuleTestBases'][] = $base;

    foreach ($modules as $folder => $module) {
        mkdir($base . '/' . $folder . '/src/Plugin', 0777, true);
        $composer = ['name' => $module['name'], 'extra' => ['marko' => ['module' => true]]];

        if ($module['namespace'] !== '') {
            $composer['autoload'] = ['psr-4' => [$module['namespace'] => 'src/']];
        }

        file_put_contents($base . '/' . $folder . '/composer.json', json_encode($composer, JSON_THROW_ON_ERROR));

        foreach ($module['plugins'] as $plugin) {
            $namespace = rtrim($module['namespace'], '\\') . '\\Plugin';
            $attribute = $plugin['attribute'] ?? '#[' . ucfirst(
                $plugin['type'],
            ) . '(sortOrder: ' . $plugin['sortOrder'] . ')]';
            $constant = isset($plugin['constant']) ? "public const int SORT_ORDER = {$plugin['constant']};\n" : '';
            $target = $plugin['target'] ?? 'SessionConfig::class';
            file_put_contents(
                $base . '/' . $folder . '/src/Plugin/' . $plugin['class'] . '.php',
                <<<PHP
                    <?php

                    declare(strict_types=1);

                    namespace $namespace;

                    use Marko\\Core\\Attributes\\After;
                    use Marko\\Core\\Attributes\\Before;
                    use Marko\\Core\\Attributes\\Plugin;
                    use Marko\\Session\\Config\\SessionConfig;

                    #[Plugin(target: $target)]
                    class {$plugin['class']}
                    {
                        $constant
                        $attribute
                        public function driver(): void {}
                    }
                    PHP,
            );
        }
    }

    return $base;
}

function validateModuleTestTool(
    string $base,
): ToolDefinition {
    $container = bootMcpContainer();
    $container->instance(ProjectPaths::class, new ProjectPaths($base));

    return new ReflectionClass(McpServer::class)
        ->getProperty('tools')
        ->getValue($container->get(McpServer::class))['validate_module'];
}

it('reports two before plugins with the same sort order on the same method', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10],
                ['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 10],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toContain(
        "- [error] Plugins have conflicting sort order (10) for before hook on 'Marko\\Session\\Config\\SessionConfig::driver()': App\\Web\\Plugin\\OnePlugin and App\\Web\\Plugin\\TwoPlugin ($base/app/web:0)\n"
        . '  → Change the sortOrder on one of the plugins. The application does not boot while they are equal.',
    )
        ->and(substr_count($text, '[error]'))->toBe(1);
});

it('reports two after plugins with the same sort order', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'after', 'sortOrder' => 5],
                ['class' => 'TwoPlugin', 'type' => 'after', 'sortOrder' => 5],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toContain(
        "Plugins have conflicting sort order (5) for after hook on 'Marko\\Session\\Config\\SessionConfig::driver()': App\\Web\\Plugin\\OnePlugin and App\\Web\\Plugin\\TwoPlugin",
    )
        ->and(substr_count($text, '[error]'))->toBe(1);
});

it('does not report a before and an after plugin that share a sort order', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10],
                ['class' => 'TwoPlugin', 'type' => 'after', 'sortOrder' => 10],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toBe('Module app/web: no issues found.');
});

it('reports a conflict with a plugin from another module', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10]],
        ],
        'app/shop' => [
            'name' => 'app/shop',
            'namespace' => 'App\\Shop\\',
            'plugins' => [['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 10]],
        ],
    ]);
    $tool = validateModuleTestTool($base);

    $web = $tool->handler->handle(['module' => 'app/web'])['content'][0]['text'];
    $shop = $tool->handler->handle(['module' => 'app/shop'])['content'][0]['text'];

    expect($web)
        ->toContain('conflicting sort order (10)')
        ->toContain('App\\Web\\Plugin\\OnePlugin')
        ->toContain('App\\Shop\\Plugin\\TwoPlugin')
        ->and($shop)
        ->toContain('conflicting sort order (10)')
        ->toContain('App\\Web\\Plugin\\OnePlugin')
        ->toContain('App\\Shop\\Plugin\\TwoPlugin');
});

it('finds plugins in a module whose namespace does not match its package name', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'Acme\\Storefront\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10],
                ['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 10],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toContain('Acme\\Storefront\\Plugin\\OnePlugin and Acme\\Storefront\\Plugin\\TwoPlugin');
});

it('reports nothing when the sort orders differ', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10],
                ['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 20],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toBe('Module app/web: no issues found.');
});

it('does not report a conflict between two other modules', function (): void {
    $base = validateModuleTestProject([
        'app/web' => ['name' => 'app/web', 'namespace' => 'App\\Web\\', 'plugins' => []],
        'app/web-admin' => [
            'name' => 'app/web-admin',
            'namespace' => 'App\\WebAdmin\\',
            'plugins' => [['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10]],
        ],
        'app/shop' => [
            'name' => 'app/shop',
            'namespace' => 'App\\Shop\\',
            'plugins' => [['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 10]],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toBe('Module app/web: no issues found.');
});

it('does not report conflicts of other modules for a module without a namespace', function (): void {
    $base = validateModuleTestProject([
        'app/plain' => ['name' => 'app/plain', 'namespace' => '', 'plugins' => []],
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10]],
        ],
        'app/shop' => [
            'name' => 'app/shop',
            'namespace' => 'App\\Shop\\',
            'plugins' => [['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 10]],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/plain'])['content'][0]['text'];

    expect($text)->toBe('Module app/plain: no issues found.');
});

it('does not report a negative sort order as a conflict with the default sort order', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'attribute' => '#[Before(sortOrder: -10)]'],
                ['class' => 'TwoPlugin', 'type' => 'before', 'attribute' => '#[Before]'],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toBe('Module app/web: no issues found.');
});

it('does not report a sort order written as a constant', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                [
                    'class' => 'OnePlugin',
                    'type' => 'before',
                    'attribute' => '#[Before(sortOrder: self::SORT_ORDER)]',
                    'constant' => 100,
                ],
                ['class' => 'TwoPlugin', 'type' => 'before', 'attribute' => '#[Before]'],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toBe('Module app/web: no issues found.');
});

it('reports two plugins with the same negative sort order', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'attribute' => '#[Before(sortOrder: -10)]'],
                ['class' => 'TwoPlugin', 'type' => 'before', 'attribute' => '#[Before(sortOrder: -10)]'],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toContain('conflicting sort order (-10) for before hook')
        ->and(substr_count($text, '[error]'))->toBe(1);
});

it('does not report two plugins whose targets cannot be read', function (string $one, string $two): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10, 'target' => $one],
                ['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 10, 'target' => $two],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toBe('Module app/web: no issues found.');
})->with([
    'concatenation' => ["'One' . 'Service'", "'Two' . 'Service'"],
    'bare constant' => ['ONE_TARGET', 'TWO_TARGET'],
    'self constant' => ['self::TARGET', 'self::TARGET'],
    'class constants' => ['Targets::ONE', 'Targets::TWO'],
]);

it('still reports two plugins with the same target written as a string', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10, 'target' => "'App\\\\Service'"],
                ['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 10, 'target' => "'App\\\\Service'"],
            ],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toContain(
        "- [error] Plugins have conflicting sort order (10) for before hook on 'App\\Service::driver()': App\\Web\\Plugin\\OnePlugin and App\\Web\\Plugin\\TwoPlugin ($base/app/web:0)\n",
    )
        ->and(substr_count($text, '[error]'))->toBe(1);
});

it('rebuilds an index written before unknown sort orders were recorded', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => [
                ['class' => 'OnePlugin', 'type' => 'before', 'sortOrder' => 10],
                ['class' => 'TwoPlugin', 'type' => 'before', 'sortOrder' => 10],
            ],
        ],
    ]);
    validateModuleTestTool($base)->handler->handle(['module' => 'app/web']);

    $payload = unserialize((string) file_get_contents("$base/.marko/index.cache"));
    $payload['format'] = 2;
    $payload['plugins'] = [];
    file_put_contents("$base/.marko/index.cache", serialize($payload));

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toContain('conflicting sort order (10)');
});
