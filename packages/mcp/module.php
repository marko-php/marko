<?php

declare(strict_types=1);

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\Config\ConfigRepositoryInterface;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Path\ProjectPaths;
use Marko\Docs\Contract\DocsSearchInterface;
use Marko\Mcp\Exceptions\McpException;
use Marko\Mcp\Protocol\JsonRpcProtocol;
use Marko\Mcp\Server\McpServer;
use Marko\Mcp\Tools\CheckConfigKeyTool;
use Marko\Mcp\Tools\FindEventObserversTool;
use Marko\Mcp\Tools\FindPluginsTargetingTool;
use Marko\Mcp\Tools\GetConfigSchemaTool;
use Marko\Mcp\Tools\ListCommandsTool;
use Marko\Mcp\Tools\ListModulesTool;
use Marko\Mcp\Tools\ListRoutesTool;
use Marko\Mcp\Tools\ResolvePreferenceTool;
use Marko\Mcp\Tools\ResolveTemplateTool;
use Marko\Mcp\Tools\Runtime\Adapters\FileLogReader;
use Marko\Mcp\Tools\Runtime\Adapters\MarkoConsoleDispatcher;
use Marko\Mcp\Tools\Runtime\Adapters\MarkoQueryConnection;
use Marko\Mcp\Tools\Runtime\Adapters\QueryConnectionFactory;
use Marko\Mcp\Tools\Runtime\AppInfoTool;
use Marko\Mcp\Tools\Runtime\Contracts\LogReaderInterface;
use Marko\Mcp\Tools\Runtime\QueryDatabaseTool;
use Marko\Mcp\Tools\Runtime\ReadLogEntriesTool;
use Marko\Mcp\Tools\Runtime\RunConsoleCommandTool;
use Marko\Mcp\Tools\SearchDocsTool;
use Marko\Mcp\Tools\UpgradeGuideTool;
use Marko\Mcp\Tools\ValidateModuleTool;
use Marko\Mcp\Upgrade\InstalledMarko;
use Marko\Mcp\Upgrade\ReleaseSource;

return [
    'bindings' => [
        // LogReaderInterface is the one runtime seam worth keeping: a future
        // log driver (syslog, cloudwatch) can implement it. read_log_entries
        // reads through it; the default parses marko/log-file's on-disk format.
        LogReaderInterface::class => fn (ContainerInterface $c): LogReaderInterface => new FileLogReader(
            logsDir: $c->get(ProjectPaths::class)->base . '/storage/logs',
        ),
        McpServer::class => function (ContainerInterface $c): McpServer {
            $server = new McpServer($c->get(JsonRpcProtocol::class));
            $index = $c->get(IndexCache::class);
            $paths = $c->get(ProjectPaths::class);

            foreach ([
                CheckConfigKeyTool::class,
                FindEventObserversTool::class,
                FindPluginsTargetingTool::class,
                GetConfigSchemaTool::class,
                ListCommandsTool::class,
                ListModulesTool::class,
                ListRoutesTool::class,
                ResolvePreferenceTool::class,
                ResolveTemplateTool::class,
                ValidateModuleTool::class,
            ] as $tool) {
                $server->registerTool($tool::definition($index));
            }

            $installedMarko = new InstalledMarko($paths->vendor . '/composer/installed.json');
            $server->registerTool(AppInfoTool::definition($installedMarko));

            // Only a call of the tool uses the network, never the start of the server
            $server->registerTool(UpgradeGuideTool::definition($installedMarko, $c->get(ReleaseSource::class)));

            // "Most recent error" is served by read_log_entries(level: error);
            // there is no separate last_error tool (and no global error-capture
            // plugin running in production to feed one).
            $server->registerTool(ReadLogEntriesTool::definition(
                $c->get(LogReaderInterface::class),
            ));

            $config = $c->get(ConfigRepositoryInterface::class);

            // Only commands in mcp.console.allowed_commands run, and commands declaring a `force` flag also need
            // mcp.console.allow_destructive (MCP_ALLOW_DESTRUCTIVE); the agent's own --force never enables them.
            $server->registerTool(RunConsoleCommandTool::definition(
                $c->get(MarkoConsoleDispatcher::class),
                allowedCommands: array_values(array_map(
                    strval(...),
                    $config->getArray('mcp.console.allowed_commands'),
                )),
                allowDestructive: $config->getBool('mcp.console.allow_destructive'),
            ));

            // Writes stay off unless the operator sets mcp.database.allow_writes (MCP_ALLOW_WRITES);
            // the agent's allowWrite/confirm arguments alone never enable them.
            $writesEnabled = $config->getBool('mcp.database.allow_writes');
            $dedicatedSettings = $config->get('mcp.database.connection');

            if ($dedicatedSettings !== null) {
                // A dedicated connection is set: build it outside any catch, so an invalid setting fails loudly
                // instead of dropping the tool or falling back to the app connection.
                try {
                    $queryConnectionFactory = $c->get(QueryConnectionFactory::class);
                } catch (Throwable $e) {
                    throw McpException::queryConnectionUnavailable($e);
                }

                $server->registerTool(QueryDatabaseTool::definition(
                    new MarkoQueryConnection($queryConnectionFactory->make($dedicatedSettings)),
                    writesEnabled: $writesEnabled,
                ));
            } else {
                try {
                    $server->registerTool(QueryDatabaseTool::definition(
                        $c->get(MarkoQueryConnection::class),
                        writesEnabled: $writesEnabled,
                    ));
                } catch (Throwable) {
                    // marko/database driver not installed — query_database tool unavailable
                }
            }

            try {
                $server->registerTool(SearchDocsTool::definition(
                    $c->get(DocsSearchInterface::class),
                ));
            } catch (Throwable) {
                // No docs driver (docs-fts/etc.) installed — search_docs unavailable
            }

            return $server;
        },
    ],
    'singletons' => [],
];
