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
 * @param array<string, array{name: string, namespace: string, plugins: list<string>}> $modules
 *        Keyed by the folder under the project (app/web); each plugin class runs before CacheConfig::driver()
 */
function validateModuleTestProject(
    array $modules,
): string {
    $base = sys_get_temp_dir() . '/marko-mcp-validate-module-' . bin2hex(random_bytes(8));
    $GLOBALS['validateModuleTestBases'][] = $base;

    foreach ($modules as $folder => $module) {
        mkdir($base . '/' . $folder . '/src/Plugin', 0777, true);
        $composer = [
            'name' => $module['name'],
            'extra' => ['marko' => ['module' => true]],
            'autoload' => ['psr-4' => [$module['namespace'] => 'src/']],
        ];

        file_put_contents($base . '/' . $folder . '/composer.json', json_encode($composer, JSON_THROW_ON_ERROR));

        foreach ($module['plugins'] as $plugin) {
            $namespace = rtrim($module['namespace'], '\\') . '\\Plugin';
            file_put_contents(
                $base . '/' . $folder . '/src/Plugin/' . $plugin . '.php',
                <<<PHP
                    <?php

                    declare(strict_types=1);

                    namespace $namespace;

                    use Marko\\Core\\Attributes\\Before;
                    use Marko\\Core\\Attributes\\Plugin;
                    use Marko\\Cache\\Config\\CacheConfig;

                    #[Plugin(target: CacheConfig::class)]
                    class $plugin
                    {
                        #[Before]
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

it('reports no issues for a module with two plugins on the same method', function (): void {
    $base = validateModuleTestProject([
        'app/web' => [
            'name' => 'app/web',
            'namespace' => 'App\\Web\\',
            'plugins' => ['OnePlugin', 'TwoPlugin'],
        ],
    ]);

    $text = validateModuleTestTool($base)->handler->handle(['module' => 'app/web'])['content'][0]['text'];

    expect($text)->toBe('Module app/web: no issues found.');
});
