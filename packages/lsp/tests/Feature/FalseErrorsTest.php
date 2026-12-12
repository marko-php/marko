<?php

declare(strict_types=1);

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;
use Marko\Lsp\Protocol\LspProtocol;
use Marko\Lsp\Server\LspServer;

const FALSE_ERRORS_DOC_URI = 'file:///project/Page.php';

/** @var list<string> $falseErrorsFolders */
$falseErrorsFolders = [];

/**
 * A project whose config has session.lifetime, session.cookie (an array with keys)
 * and vite.dev_server_stylesheets (an empty array).
 */
function falseErrorsProject(): string
{
    global $falseErrorsFolders;

    $root = sys_get_temp_dir() . '/lsp-false-errors-' . bin2hex(random_bytes(8));
    $falseErrorsFolders[] = $root;

    mkdir($root . '/config', 0755, true);
    file_put_contents(
        $root . '/config/session.php',
        "<?php\n\nreturn [\n    'lifetime' => 120,\n    'cookie' => [\n        'name' => 'sid',\n        'secure' => true,\n    ],\n];\n",
    );
    file_put_contents(
        $root . '/config/vite.php',
        "<?php\n\nreturn [\n    'dev_server_stylesheets' => [],\n];\n",
    );

    file_put_contents(
        $root . '/config/mailer.php',
        "<?php\n\nreturn array_merge(['host' => 'localhost'], ['port' => 25]);\n",
    );
    file_put_contents(
        $root . '/config/queue.php',
        "<?php\n\nreturn [\n    'connections' => [...\$defaults, 'sync' => ['driver' => 'sync']],\n    'to' => ['a@example.com'],\n];\n",
    );

    return $root;
}

function falseErrorsRemove(
    string $folder,
): void {
    if (!is_dir($folder)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        ($item->isDir() && !$item->isLink())
            ? rmdir($item->getPathname())
            : unlink($item->getPathname());
    }

    rmdir($folder);
}

/**
 * @return array{protocol: LspProtocol, output: resource}
 */
function falseErrorsServer(
    string $root,
): array {
    $container = new Container();
    $container->instance(ContainerInterface::class, $container);
    $container->instance(ProjectPaths::class, new ProjectPaths($root));

    $input = fopen('php://memory', 'r+');
    $output = fopen('php://memory', 'r+');
    $protocol = new LspProtocol($input, $output);
    $container->instance(LspProtocol::class, $protocol);

    $parser = new ManifestParser();
    $registry = new BindingRegistry($container);
    $registry->registerModule($parser->parse(dirname(__DIR__, 3) . '/codeindexer'));
    $registry->registerModule($parser->parse(dirname(__DIR__, 2)));

    $container->get(LspServer::class);

    return ['protocol' => $protocol, 'output' => $output];
}

/**
 * @return list<array<string, mixed>>
 */
function falseErrorsFrames(
    string $raw,
): array {
    $frames = [];

    while (preg_match('/^Content-Length: (\d+)\r\n\r\n/', $raw, $m)) {
        $body = substr($raw, strlen($m[0]), (int) $m[1]);
        $frames[] = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $raw = substr($raw, strlen($m[0]) + (int) $m[1]);
    }

    return $frames;
}

/**
 * Opens the document, then asks for its diagnostics. Returns the diagnostics of the
 * single publishDiagnostics frame and the items of the textDocument/diagnostic response.
 *
 * @return array{published: list<array<string, mixed>>, pulled: list<array<string, mixed>>}
 */
function falseErrorsDiagnostics(
    string $documentText,
): array {
    $server = falseErrorsServer(falseErrorsProject());
    $protocol = $server['protocol'];

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => ['textDocument' => ['uri' => FALSE_ERRORS_DOC_URI, 'text' => $documentText]],
    ]));

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'id' => 7,
        'method' => 'textDocument/diagnostic',
        'params' => ['textDocument' => ['uri' => FALSE_ERRORS_DOC_URI]],
    ]));

    rewind($server['output']);
    $frames = falseErrorsFrames(stream_get_contents($server['output']));

    $published = array_values(array_filter(
        $frames,
        fn (array $frame): bool => ($frame['method'] ?? null) === 'textDocument/publishDiagnostics',
    ));
    $response = array_find($frames, fn (array $frame): bool => ($frame['id'] ?? null) === 7)
        ?? throw new RuntimeException('No response with id 7');

    expect($published)->toHaveCount(1);

    return ['published' => $published[0]['params']['diagnostics'], 'pulled' => $response['result']['items']];
}

/**
 * @param list<array<string, mixed>> $diagnostics
 * @return list<string>
 */
function falseErrorsSummary(
    array $diagnostics,
): array {
    return array_map(
        fn (array $diagnostic): string => 'line ' . $diagnostic['range']['start']['line'] . ': ' . $diagnostic['message'],
        $diagnostics,
    );
}

afterEach(function (): void {
    global $falseErrorsFolders;

    foreach ($falseErrorsFolders as $folder) {
        falseErrorsRemove($folder);
    }

    $falseErrorsFolders = [];
});

it('accepts a config section read with getArray, and an empty array value', function (): void {
    $diagnostics = falseErrorsDiagnostics(<<<'PHP'
        <?php
        $config->getArray('session.cookie');
        $config->getArray('vite.dev_server_stylesheets');
        PHP);

    expect(falseErrorsSummary($diagnostics['published']))->toBeEmpty()
        ->and(falseErrorsSummary($diagnostics['pulled']))->toBeEmpty();
});

it('does not report a key of a config file that cannot be read statically', function (): void {
    $diagnostics = falseErrorsDiagnostics(<<<'PHP'
        <?php
        $config->getString('mailer.host');
        $config->getInt('mailer.port');
        $config->getArray('mailer');
        $config->getString('queue.connections.redis.host');
        $config->getString('queue.connections.sync.driver');
        $config->getString('queue.to.0');
        $config->getString('queue.to.1');
        $config->getString("session.$name");
        $config->getString('session.' . $name);
        PHP);

    expect(falseErrorsSummary($diagnostics['published']))->toBeEmpty()
        ->and(falseErrorsSummary($diagnostics['pulled']))->toBeEmpty();
});

it('still reports a misspelled key of a config file that was read completely', function (): void {
    $diagnostics = falseErrorsDiagnostics(<<<'PHP'
        <?php
        $config->getInt('session.lifetim');
        $config->getString('session.cookie.nme');
        $config->getString('nothing.here');
        $config->getString('queue.nothing');
        PHP);

    expect(falseErrorsSummary($diagnostics['published']))->toBe([
        'line 1: Unknown config key: session.lifetim',
        'line 2: Unknown config key: session.cookie.nme',
        'line 3: Unknown config key: nothing.here',
        'line 4: Unknown config key: queue.nothing',
    ])
        ->and(falseErrorsSummary($diagnostics['pulled']))->toBe(falseErrorsSummary($diagnostics['published']));
});

it('publishes no diagnostics for the reproduction document', function (): void {
    $diagnostics = falseErrorsDiagnostics(<<<'PHP'
        <?php
        $config->get('session.lifetime');
        $config->getArray('session.cookie');
        $config->getArray('vite.dev_server_stylesheets');
        $config->has('feature.optional');
        $container->get('some.service');
        $session->get('cart');
        #[Command(name: 'list')]
        PHP);

    expect(falseErrorsSummary($diagnostics['published']))->toBeEmpty()
        ->and(falseErrorsSummary($diagnostics['pulled']))->toBeEmpty();
});
