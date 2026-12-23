<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\ValueObject\PluginEntry;
use Marko\Mcp\Protocol\JsonRpcProtocol;
use Marko\Mcp\Server\McpServer;
use Marko\Mcp\Tools\FindPluginsTargetingTool;

function makeFakeIndexCacheForPlugins(
    array $plugins = [],
): IndexCache {
    /** @noinspection PhpMissingParentConstructorInspection - Test stub intentionally skips parent */
    return new class ($plugins) extends IndexCache
    {
        /** @noinspection PhpMissingParentConstructorInspection */
        public function __construct(
            private readonly array $plugs,
        ) {
            // Skip parent constructor
        }

        public function findPluginsForTarget(
            string $targetClass,
        ): array {
            return array_values(
                array_filter($this->plugs, fn (PluginEntry $p) => $p->target === $targetClass),
            );
        }
    };
}

it('registers find_plugins_targeting tool', function (): void {
    $in = fopen('php://memory', 'w+');
    $out = fopen('php://memory', 'w+');
    $protocol = new JsonRpcProtocol($in, $out);
    $server = new McpServer($protocol);

    $tool = FindPluginsTargetingTool::definition(makeFakeIndexCacheForPlugins());
    $server->registerTool($tool);

    $protocol->handleMessage(json_encode(['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1]));
    rewind($out);
    $response = json_decode((string) stream_get_contents($out), true);

    $names = array_column($response['result']['tools'], 'name');
    expect($names)->toContain('find_plugins_targeting');
});

it('lists plugins targeting a class by name and points to plugin:list for the order', function (): void {
    $index = makeFakeIndexCacheForPlugins([
        new PluginEntry('App\Plugins\StockPlugin', 'App\Services\OrderService', 'place', 'after'),
        new PluginEntry('App\Plugins\FraudPlugin', 'App\Services\OrderService', 'place', 'before'),
    ]);
    $tool = FindPluginsTargetingTool::definition($index);

    $result = $tool->handler->handle(['target' => 'App\Services\OrderService']);

    expect($result['content'][0]['text'])->toBe(
        "Plugins targeting App\\Services\\OrderService:\n"
        . "App\\Plugins\\FraudPlugin::place [before]\n"
        . "App\\Plugins\\StockPlugin::place [after]\n"
        . 'Listed by class name. The run order comes from `marko plugin:list`.',
    );
});

it('returns empty list for classes with no plugins', function (): void {
    $index = makeFakeIndexCacheForPlugins();
    $tool = FindPluginsTargetingTool::definition($index);

    $result = $tool->handler->handle(['target' => 'App\Services\NonExistentService']);

    expect($result['content'][0]['text'])->toContain('No plugins found for');
});
