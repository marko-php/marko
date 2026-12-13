<?php

declare(strict_types=1);

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Module\ManifestParser;
use Marko\Core\Path\ProjectPaths;
use Marko\Lsp\Protocol\LspProtocol;
use Marko\Lsp\Server\LspServer;

const TRANSLATION_KEYS_DOC_URI = 'file:///project/Page.php';

/** @var list<string> $translationKeysFolders */
$translationKeysFolders = [];

/**
 * A project with the module app/blog and the project's own lang folder.
 *
 * app/blog/lang/en/posts.php: title, intro
 * app/blog/lang/de/posts.php: title, outro
 * lang/en/posts.php: title
 */
function translationKeysProject(): string
{
    global $translationKeysFolders;

    $root = sys_get_temp_dir() . '/lsp-translation-keys-' . bin2hex(random_bytes(8));
    $translationKeysFolders[] = $root;

    mkdir($root . '/app/blog/lang/en', 0755, true);
    mkdir($root . '/app/blog/lang/de', 0755, true);
    mkdir($root . '/lang/en', 0755, true);
    file_put_contents(
        $root . '/app/blog/composer.json',
        json_encode(['name' => 'app/blog', 'extra' => ['marko' => ['module' => true]]]),
    );
    file_put_contents(
        $root . '/app/blog/lang/en/posts.php',
        "<?php\n\nreturn [\n    'title' => 'Posts',\n    'intro' => 'Welcome',\n];\n",
    );
    file_put_contents(
        $root . '/app/blog/lang/de/posts.php',
        "<?php\n\nreturn [\n    'title' => 'Beitraege',\n    'outro' => 'Tschuess',\n];\n",
    );
    file_put_contents(
        $root . '/lang/en/posts.php',
        "<?php\n\nreturn [\n    'title' => 'Project posts',\n];\n",
    );

    return $root;
}

function translationKeysRemove(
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
function translationKeysServer(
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
 * Sends didOpen, then one request, and returns the response frame that has the request's id.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function translationKeysRequest(
    array $server,
    string $documentText,
    string $method,
    array $params = [],
): array {
    $protocol = $server['protocol'];
    $output = $server['output'];

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => ['textDocument' => ['uri' => TRANSLATION_KEYS_DOC_URI, 'text' => $documentText]],
    ]));

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'id' => 7,
        'method' => $method,
        'params' => array_merge(['textDocument' => ['uri' => TRANSLATION_KEYS_DOC_URI]], $params),
    ]));

    rewind($output);
    $raw = stream_get_contents($output);

    return array_find(translationKeysFrames($raw), fn (array $frame): bool => ($frame['id'] ?? null) === 7)
        ?? throw new RuntimeException('No response with id 7 in: ' . $raw);
}

/**
 * @return list<array<string, mixed>>
 */
function translationKeysFrames(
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
 * A document that calls get() with each key on a typed translator.
 *
 * @param list<string> $keys
 */
function translationKeysDocument(
    array $keys,
): string {
    $calls = implode(' ', array_map(fn (string $key): string => "\$translator->get('$key');", $keys));

    return '<?php function demo(\Marko\Translation\Contracts\TranslatorInterface $translator) { ' . $calls . ' }';
}

/**
 * @param list<string> $keys
 * @return list<string>
 */
function translationKeysDiagnosticMessages(
    array $keys,
): array {
    $server = translationKeysServer(translationKeysProject());
    $frame = translationKeysRequest($server, translationKeysDocument($keys), 'textDocument/diagnostic');

    return array_column($frame['result']['items'], 'message');
}

afterEach(function (): void {
    global $translationKeysFolders;

    foreach ($translationKeysFolders as $folder) {
        translationKeysRemove($folder);
    }

    $translationKeysFolders = [];
});

it('reports no diagnostic for a key of a module or of the project', function (): void {
    $messages = translationKeysDiagnosticMessages(['posts.title', 'posts.intro', 'blog::posts.title']);

    expect($messages)->toBeEmpty();
});

it('still reports a key that no lang file has', function (): void {
    $messages = translationKeysDiagnosticMessages(['posts.missing', 'blog::posts.missing']);

    expect($messages)->toBe([
        'Unknown translation key: posts.missing',
        'Unknown translation key: blog::posts.missing',
    ]);
});

it('does not report a key with a namespace that no module has', function (): void {
    $messages = translationKeysDiagnosticMessages(['shop::posts.title', 'app/blog::posts.title']);

    expect($messages)->toBeEmpty();
});

it('completes plain and namespaced keys once each through LspServer', function (): void {
    $lineText = '<?php $translator->get(\'';
    $server = translationKeysServer(translationKeysProject());
    $frame = translationKeysRequest(
        $server,
        $lineText,
        'textDocument/completion',
        ['position' => ['line' => 0, 'character' => strlen($lineText)]],
    );
    $labels = array_column($frame['result']['items'], 'label');
    sort($labels);

    expect($labels)->toBe(['blog::posts.intro', 'blog::posts.title', 'posts.intro', 'posts.title']);
});

/**
 * Asks for the definition of a key written in a get() call, with the cursor inside the string.
 *
 * @return array{root: string, result: ?array<string, mixed>}
 */
function translationKeysDefinition(
    string $key,
): array {
    $root = translationKeysProject();
    $lineText = "<?php \$translator->get('$key');";
    $frame = translationKeysRequest(
        translationKeysServer($root),
        $lineText,
        'textDocument/definition',
        ['position' => ['line' => 0, 'character' => strlen("<?php \$translator->get('") + 1]],
    );

    return ['root' => $root, 'result' => $frame['result']];
}

it('points to the file whose translation is used', function (): void {
    $plain = translationKeysDefinition('posts.title');
    $namespaced = translationKeysDefinition('blog::posts.title');

    expect($plain['result']['uri'])->toBe('file://' . $plain['root'] . '/lang/en/posts.php')
        ->and($plain['result']['range']['start']['line'])->toBe(3)
        ->and($namespaced['result']['uri'])->toBe('file://' . $namespaced['root'] . '/app/blog/lang/en/posts.php')
        ->and($namespaced['result']['range']['start']['line'])->toBe(3);
});

it('opens the default locale when another locale sorts first', function (): void {
    $definition = translationKeysDefinition('blog::posts.title');

    expect($definition['result']['uri'])->toEndWith('/app/blog/lang/en/posts.php');
});

it('opens another locale when the default locale does not have the key', function (): void {
    $definition = translationKeysDefinition('blog::posts.outro');

    expect($definition['result']['uri'])->toEndWith('/app/blog/lang/de/posts.php')
        ->and($definition['result']['range']['start']['line'])->toBe(4);
});

it('lists every locale of a namespaced key on hover', function (): void {
    $lineText = '<?php $translator->get(\'blog::posts.title\');';
    $frame = translationKeysRequest(
        translationKeysServer(translationKeysProject()),
        $lineText,
        'textDocument/hover',
        ['position' => ['line' => 0, 'character' => strlen('<?php $translator->get(\'') + 1]],
    );
    $markdown = $frame['result']['contents']['value'];

    expect($markdown)
        ->toContain('**blog::posts.title**')
        ->toContain('- _en_: `')
        ->toContain('/app/blog/lang/en/posts.php:4`')
        ->toContain('- _de_: `')
        ->toContain('/app/blog/lang/de/posts.php:4`');
});
