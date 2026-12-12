<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Mcp\Server\McpServer;
use Marko\Mcp\Tools\ToolDefinition;

require_once __DIR__ . '/../Helpers.php';

/** @var list<string> $checkConfigKeyTestBases */
$GLOBALS['checkConfigKeyTestBases'] = [];

afterEach(function (): void {
    foreach ($GLOBALS['checkConfigKeyTestBases'] as $base) {
        checkConfigKeyTestRemove($base);
    }

    $GLOBALS['checkConfigKeyTestBases'] = [];
});

function checkConfigKeyTestRemove(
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
            checkConfigKeyTestRemove($path . '/' . $entry);
        }
    }

    rmdir($path);
}

/**
 * Write a project whose config/session.php holds the given contents and return the project path.
 */
function checkConfigKeyTestProject(
    string $sessionConfig,
): string {
    $base = sys_get_temp_dir() . '/marko-mcp-check-config-key-' . bin2hex(random_bytes(8));
    $GLOBALS['checkConfigKeyTestBases'][] = $base;

    mkdir($base . '/config', 0777, true);
    file_put_contents($base . '/config/session.php', $sessionConfig);

    return $base;
}

function checkConfigKeyTestTool(
    string $base,
): ToolDefinition {
    $container = bootMcpContainer();
    $container->instance(ProjectPaths::class, new ProjectPaths($base));

    return new ReflectionClass(McpServer::class)
        ->getProperty('tools')
        ->getValue($container->get(McpServer::class))['check_config_key'];
}

it('reports a config section as existing with the check_config_key tool', function (): void {
    $base = checkConfigKeyTestProject(
        "<?php\n\nreturn [\n    'cookie' => [\n        'name' => 'sid',\n    ],\n];\n",
    );

    $result = checkConfigKeyTestTool($base)->handler->handle(['key' => 'session.cookie']);

    expect($result['content'][0]['text'])->toContain('exists: true')
        ->and($result['content'][0]['text'])->toContain('key: session.cookie')
        ->and($result['content'][0]['text'])->toContain('type: array');
});
