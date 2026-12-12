<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\DocsFts\Indexing\FtsIndexBuilder;
use Marko\Mcp\Protocol\JsonRpcProtocol;
use Marko\Mcp\Server\McpServer;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    with: ['docs-fts'],
    files: [
        ...packageAppModule('PackageApps\\Mcp\\', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\DocsFts\FtsSearch;
            use Marko\DocsMarkdown\MarkdownRepository;
            use Marko\Mcp\Protocol\JsonRpcProtocol;

            // mcp:serve reads standard input and writes to STDOUT, so the protocol answers into a file of the project
            return [
                'singletons' => [
                    JsonRpcProtocol::class,
                ],
                'arguments' => [
                    MarkdownRepository::class => ['docsPath' => dirname(__DIR__, 2) . '/docs'],
                    FtsSearch::class => ['indexPath' => dirname(__DIR__, 2) . '/storage/docs.sqlite'],
                    JsonRpcProtocol::class => [
                        'output' => fn () => fopen(dirname(__DIR__, 2) . '/storage/mcp.out', 'w'),
                    ],
                ],
            ];
            PHP),
        'docs/intro.md' => <<<'MD'
            ---
            title: Introduction
            ---

            # Introduction

            Start here.
            MD,
        'docs/guide/caching.md' => <<<'MD'
            ---
            title: Caching guide
            ---

            # Caching guide

            Remember expensive results with the tagged cache.
            MD,
    ],
    use: function (Application $app): void {
        // docs-fts:build writes into the package folder, so the index is built into the project's storage/
        $app->container->get(FtsIndexBuilder::class)->build(getcwd() . '/storage/docs.sqlite');

        // The server registers its methods and tools on the protocol when it is built
        $app->container->get(McpServer::class);
        $protocol = $app->container->get(JsonRpcProtocol::class);

        $send = fn (array $message) => $protocol->handleMessage(
            json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR),
        );

        $send(['id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-11-25', 'capabilities' => []]]);
        $send(['id' => 2, 'method' => 'tools/list']);
        $send(['id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'list_modules', 'arguments' => []]]);
        $send(['id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'search_docs', 'arguments' => ['query' => 'tagged']]]);

        // Every answer is one line of JSON
        $answers = array_column(
            array_map(
                fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
                array_filter(explode("\n", (string) file_get_contents(getcwd() . '/storage/mcp.out'))),
            ),
            null,
            'id',
        );
        $tools = array_column($answers[2]['result']['tools'], 'name');

        expect($answers[1]['result']['serverInfo']['name'])->toBe('marko-mcp')
            ->and($tools)->toContain('list_modules', 'find_event_observers', 'search_docs')
            ->and($answers[3]['result']['content'][0]['text'])->toContain('app/package-app')
            ->and($answers[4]['result']['content'][0]['text'])
            ->toContain('## Caching guide')
            ->toContain('ID: guide/caching')
            ->toContain('<mark>tagged</mark>');
    },
);
