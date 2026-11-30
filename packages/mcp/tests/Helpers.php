<?php

declare(strict_types=1);

use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;
use Marko\Testing\Fake\FakeConfigRepository;

/**
 * The mcp config keys the module reads, with the shipped defaults unless overridden.
 *
 * @param array<string, mixed> $overrides
 */
function mcpConfig(
    array $overrides = [],
): FakeConfigRepository {
    return new FakeConfigRepository([
        'mcp.allow_production' => false,
        'mcp.console.allowed_commands' => ['route:list', 'module:list'],
        'mcp.console.allow_destructive' => false,
        'mcp.database.allow_writes' => false,
        'mcp.database.connection' => null,
        ...$overrides,
    ]);
}

function bootMcpContainer(): Container
{
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ProjectPaths::class, new ProjectPaths(sys_get_temp_dir()));
    $container->instance(ConfigRepositoryInterface::class, mcpConfig());

    $parser = new ManifestParser();
    $registry = new BindingRegistry($container);

    $registry->registerModule($parser->parse(dirname(__DIR__, 2) . '/codeindexer'));
    $registry->registerModule($parser->parse(dirname(__DIR__)));

    return $container;
}
