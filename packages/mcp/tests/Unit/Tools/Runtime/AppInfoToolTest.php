<?php

declare(strict_types=1);

use Marko\Core\Path\ProjectPaths;
use Marko\Mcp\Server\McpServer;
use Marko\Mcp\Tools\Runtime\AppInfoTool;
use Marko\Mcp\Upgrade\InstalledMarko;

require_once __DIR__ . '/../../../Helpers.php';

it('registers app_info tool returning PHP Marko DB engine and package versions', function (): void {
    $definition = AppInfoTool::definition(
        new InstalledMarko(sys_get_temp_dir() . '/marko-missing-' . bin2hex(random_bytes(8)) . '/installed.json'),
    );

    expect($definition->name)->toBe('app_info');

    $result = $definition->handler->handle([]);
    $text = $result['content'][0]['text'];

    expect($text)->toContain(PHP_VERSION)
        ->toContain('Marko version: unknown')
        ->not->toContain('Installed marko/* packages');
});

it('shows the installed Marko version in app_info and not the version of the app', function (): void {
    $base = sys_get_temp_dir() . '/marko-app-info-' . bin2hex(random_bytes(8));
    mkdir($base . '/vendor/composer', recursive: true);
    file_put_contents($base . '/composer.json', json_encode(['version' => '9.9.9'], JSON_THROW_ON_ERROR));
    file_put_contents($base . '/vendor/composer/installed.json', json_encode(['packages' => [
        ['name' => 'marko/mcp', 'version' => 'v0.18.1'],
        ['name' => 'acme/blog', 'version' => '2.0.0'],
        ['name' => 'marko/core', 'version' => 'v0.18.0'],
    ]], JSON_THROW_ON_ERROR));

    try {
        $container = bootMcpContainer();
        $container->instance(ProjectPaths::class, new ProjectPaths($base));

        $tools = new ReflectionClass(McpServer::class)
            ->getProperty('tools')
            ->getValue($container->get(McpServer::class));
        $text = $tools['app_info']->handler->handle([])['content'][0]['text'];
    } finally {
        unlink($base . '/composer.json');
        unlink($base . '/vendor/composer/installed.json');
        rmdir($base . '/vendor/composer');
        rmdir($base . '/vendor');
        rmdir($base);
    }

    expect($text)->toContain("Marko version: 0.18.0\n")
        ->toContain("Installed marko/* packages:\n  marko/core: v0.18.0\n  marko/mcp: v0.18.1")
        ->not->toContain('9.9.9')
        ->not->toContain('acme/blog');
});
