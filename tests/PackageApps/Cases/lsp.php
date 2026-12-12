<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Lsp\Protocol\LspProtocol;
use Marko\Lsp\Server\LspServer;
use Marko\Tests\PackageApps\PackageCase;

return new PackageCase(
    files: [
        ...packageAppModule('PackageApps\\Lsp\\', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Marko\Lsp\Protocol\LspProtocol;

            // lsp:serve reads standard input and writes to STDOUT, so the protocol answers into a file of the project
            return [
                'singletons' => [
                    LspProtocol::class,
                ],
                'arguments' => [
                    LspProtocol::class => [
                        'output' => fn () => fopen(dirname(__DIR__, 2) . '/storage/lsp.out', 'w'),
                    ],
                ],
            ];
            PHP),
        'config/blog.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'posts_per_page' => 10,
                'site_name' => 'My Blog',
            ];
            PHP,
    ],
    use: function (Application $app): void {
        $rebuilt = runIntegrationCommand($app, 'indexer:rebuild', ['--no-interaction']);

        // The server registers its methods on the protocol when it is built
        $app->container->get(LspServer::class);
        $protocol = $app->container->get(LspProtocol::class);

        $uri = 'file:///project/app/package-app/src/PostSettings.php';
        $line = '        $perPage = $this->config->getInt(\'blog.po';
        $send = fn (array $message) => $protocol->handleMessage(
            json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR),
        );

        $send(['id' => 1, 'method' => 'initialize', 'params' => ['capabilities' => []]]);
        $send(['method' => 'initialized', 'params' => []]);
        $send([
            'method' => 'textDocument/didOpen',
            'params' => ['textDocument' => ['uri' => $uri, 'text' => "<?php\n$line\n"]],
        ]);
        $send([
            'id' => 2,
            'method' => 'textDocument/completion',
            'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 1, 'character' => strlen($line)]],
        ]);

        // Every answer is a frame: "Content-Length: N", an empty line, then N bytes of JSON
        $frames = array_map(
            fn (string $frame): array => json_decode(
                explode("\r\n\r\n", $frame, 2)[1],
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
            array_slice(explode('Content-Length: ', (string) file_get_contents(getcwd() . '/storage/lsp.out')), 1),
        );
        $answers = array_column(array_filter($frames, fn (array $frame): bool => isset($frame['id'])), null, 'id');
        $items = array_column($answers[2]['result']['items'], null, 'label');

        expect($rebuilt['exitCode'])->toBe(0)
            ->and($answers[1]['result']['serverInfo']['name'])->toBe('marko-lsp')
            ->and($answers[1]['result']['capabilities'])->toHaveKeys(
                ['completionProvider', 'definitionProvider', 'hoverProvider'],
            )
            ->and($answers[2]['result']['isIncomplete'])->toBeFalse()
            ->and(array_keys($items))->toBe(['blog.posts_per_page'])
            ->and($items['blog.posts_per_page']['detail'])->toBe('int = 10')
            ->and($items['blog.posts_per_page']['documentation'])->toContain('From module: project')
            ->and($items['blog.posts_per_page']['insertText'])->toBe('blog.posts_per_page');
    },
);
