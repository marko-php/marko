<?php

declare(strict_types=1);

use Marko\CodeIndexer\Attributes\AttributeParser;
use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Config\ConfigScanner;
use Marko\CodeIndexer\Module\ModuleWalker;
use Marko\CodeIndexer\Translations\TranslationScanner;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;
use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\CodeIndexer\Views\TemplateScanner;
use Marko\Core\Path\ProjectPaths;
use Marko\Lsp\Features\AttributeFeature;
use Marko\Lsp\Features\CodeLensFeature;
use Marko\Lsp\Features\ConfigKeyFeature;
use Marko\Lsp\Features\TemplateFeature;
use Marko\Lsp\Features\TranslationFeature;
use Marko\Lsp\Protocol\LspProtocol;
use Marko\Lsp\Server\DiagnosticsNotifier;
use Marko\Lsp\Server\DocumentStore;
use Marko\Lsp\Server\LspServer;

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function makeDiagnosticsNullIndexCache(
    string $root,
): IndexCache {
    $emptyWalker = new class () extends ModuleWalker
    {
        public function __construct() {}

        public function walk(): array
        {
            return [];
        }
    };
    $emptyAttributeParser = new class () extends AttributeParser
    {
        public function observers(
            ModuleInfo $m,
        ): array {
            return [];
        }

        public function plugins(
            ModuleInfo $m,
        ): array {
            return [];
        }

        public function preferences(
            ModuleInfo $m,
        ): array {
            return [];
        }

        public function commands(
            ModuleInfo $m,
        ): array {
            return [];
        }

        public function routes(
            ModuleInfo $m,
        ): array {
            return [];
        }
    };
    $emptyConfigScanner = new class () extends ConfigScanner
    {
        public function scan(
            ModuleInfo $m,
        ): array {
            return [];
        }
    };
    $emptyTemplateScanner = new class () extends TemplateScanner
    {
        public function scan(
            ModuleInfo $m,
        ): array {
            return [];
        }
    };
    $emptyTranslationScanner = new class () extends TranslationScanner
    {
        public function scan(
            ModuleInfo $m,
        ): array {
            return [];
        }
    };

    return new IndexCache(
        new ProjectPaths($root),
        $emptyWalker,
        $emptyAttributeParser,
        $emptyConfigScanner,
        $emptyTemplateScanner,
        $emptyTranslationScanner,
    );
}

function makeIndexCacheWithConfigKey(
    string $key,
): IndexCache {
    $stubModule = new ModuleInfo(name: 'test', path: '/test', namespace: 'Test');
    $walker = new class ($stubModule) extends ModuleWalker
    {
        public function __construct(private ModuleInfo $module) {}

        public function walk(): array
        {
            return [$this->module];
        }
    };
    $emptyAttributeParser = new class () extends AttributeParser
    {
        public function observers(
            ModuleInfo $m,
        ): array {
            return [];
        }

        public function plugins(
            ModuleInfo $m,
        ): array {
            return [];
        }

        public function preferences(
            ModuleInfo $m,
        ): array {
            return [];
        }

        public function commands(
            ModuleInfo $m,
        ): array {
            return [];
        }

        public function routes(
            ModuleInfo $m,
        ): array {
            return [];
        }
    };
    $configScanner = new class ($key) extends ConfigScanner
    {
        public function __construct(private string $configKey) {}

        public function scan(
            ModuleInfo $m,
        ): array {
            return [new ConfigKeyEntry(
                key: $this->configKey,
                type: 'string',
                defaultValue: null,
                module: 'test',
                file: '/test/config.php',
                line: 1,
            )];
        }
    };
    $emptyTemplateScanner = new class () extends TemplateScanner
    {
        public function scan(
            ModuleInfo $m,
        ): array {
            return [];
        }
    };
    $emptyTranslationScanner = new class () extends TranslationScanner
    {
        public function scan(
            ModuleInfo $m,
        ): array {
            return [];
        }
    };

    // Use a unique temp dir so IndexCache can build its cache file
    $tmpDir = sys_get_temp_dir() . '/lsp-test-index-' . bin2hex(random_bytes(6));
    mkdir($tmpDir, 0755, true);

    $cache = new IndexCache(
        new ProjectPaths($tmpDir),
        $walker,
        $emptyAttributeParser,
        $configScanner,
        $emptyTemplateScanner,
        $emptyTranslationScanner,
    );
    $cache->build();

    return $cache;
}

/** @return array<int, array<string, mixed>> All publishDiagnostics notifications captured from the output stream */
function capturePublishedDiagnostics(
    mixed $out,
): array {
    rewind($out);
    $raw = (string) stream_get_contents($out);
    $notifications = [];
    $offset = 0;

    while (($pos = strpos($raw, 'Content-Length:', $offset)) !== false) {
        $headerEnd = strpos($raw, "\r\n\r\n", $pos);
        if ($headerEnd === false) {
            break;
        }
        $header = substr($raw, $pos, $headerEnd - $pos);
        preg_match('/Content-Length:\s*(\d+)/i', $header, $m);
        $length = (int) ($m[1] ?? 0);
        $bodyStart = $headerEnd + 4;
        $body = substr($raw, $bodyStart, $length);
        $decoded = json_decode($body, true);
        if (
            is_array($decoded)
            && ($decoded['method'] ?? '') === 'textDocument/publishDiagnostics'
        ) {
            $notifications[] = $decoded;
        }
        $offset = $bodyStart + $length;
    }

    return $notifications;
}

function makeServerWithNotifier(
    IndexCache $index,
): array {
    $in = fopen('php://memory', 'w+');
    $out = fopen('php://memory', 'w+');
    $protocol = new LspProtocol($in, $out);
    $notifier = new DiagnosticsNotifier($protocol);
    $server = new LspServer(
        protocol: $protocol,
        documents: new DocumentStore(),
        attributes: new AttributeFeature($index),
        codeLens: new CodeLensFeature($index),
        configKeys: new ConfigKeyFeature($index),
        templates: new TemplateFeature($index),
        translations: new TranslationFeature($index),
        notifier: $notifier,
    );

    return [$server, $protocol, $out];
}

// ---------------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------------

beforeEach(function (): void {
    $this->diagnosticsRoot = sys_get_temp_dir() . '/lsp-null-index-' . bin2hex(random_bytes(6));
    mkdir($this->diagnosticsRoot, 0755, true);
});

afterEach(function (): void {
    $cacheDirectory = $this->diagnosticsRoot . '/.marko';
    if (is_file($cacheDirectory . '/index.cache')) {
        unlink($cacheDirectory . '/index.cache');
    }
    if (is_dir($cacheDirectory)) {
        rmdir($cacheDirectory);
    }
    rmdir($this->diagnosticsRoot);
});

it('publishes diagnostics on textDocument/didOpen when ConfigKeyFeature finds unknown keys', function (): void {
    // Index has no known keys, so any config() call is "unknown"
    $index = makeDiagnosticsNullIndexCache($this->diagnosticsRoot);
    [$server, $protocol, $out] = makeServerWithNotifier($index);

    $didOpen = json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => [
            'textDocument' => [
                'uri' => 'file:///app/Test.php',
                'text' => "<?php\nfunction demo(\\Marko\\Config\\ConfigRepositoryInterface \$config): void\n{\n    \$val = \$config->get('not.a.real.key');\n}\n",
            ],
        ],
    ]);

    $protocol->handleMessage($didOpen);

    $notifications = capturePublishedDiagnostics($out);
    expect($notifications)->not->toBeEmpty()
        ->and($notifications[0]['params']['uri'])->toBe('file:///app/Test.php')
        ->and($notifications[0]['params']['diagnostics'])->not->toBeEmpty();
});

it('publishes diagnostics on textDocument/didChange when document is modified', function (): void {
    $index = makeDiagnosticsNullIndexCache($this->diagnosticsRoot);
    [$server, $protocol, $out] = makeServerWithNotifier($index);

    // First open with clean content
    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => [
            'textDocument' => [
                'uri' => 'file:///app/Test.php',
                'text' => "<?php\n",
            ],
        ],
    ]));

    // Clear and rewind to only capture change notifications
    rewind($out);
    ftruncate($out, 0);

    // Now change with content that has an unknown key
    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didChange',
        'params' => [
            'textDocument' => ['uri' => 'file:///app/Test.php'],
            'contentChanges' => [['text' => "<?php\nfunction demo(\\Marko\\Config\\ConfigRepositoryInterface \$config): void\n{\n    \$config->get('missing.key');\n}\n"]],
        ],
    ]));

    $notifications = capturePublishedDiagnostics($out);
    expect($notifications)->not->toBeEmpty()
        ->and($notifications[0]['params']['uri'])->toBe('file:///app/Test.php')
        ->and($notifications[0]['params']['diagnostics'])->not->toBeEmpty();
});

it('aggregates diagnostics from multiple features into one notification', function (): void {
    // Empty index means both ConfigKeyFeature and TranslationFeature will flag unknowns
    $index = makeDiagnosticsNullIndexCache($this->diagnosticsRoot);
    [$server, $protocol, $out] = makeServerWithNotifier($index);

    // Text that triggers both config and translation diagnostics
    $text = "<?php\nfunction demo(\\Marko\\Config\\ConfigRepositoryInterface \$config, \\Marko\\Translation\\Contracts\\TranslatorInterface \$trans): void\n{\n    \$config->get('bad.config.key');\n    \$trans->get('bad.translation.key');\n}\n";

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => [
            'textDocument' => [
                'uri' => 'file:///app/Multi.php',
                'text' => $text,
            ],
        ],
    ]));

    $notifications = capturePublishedDiagnostics($out);
    expect($notifications)->toHaveCount(1);
    expect(count($notifications[0]['params']['diagnostics']))->toBeGreaterThanOrEqual(2);
});

it('publishes empty diagnostics array when no issues are found (clears prior diagnostics)', function (): void {
    // Use a document with no config() or translation calls — no features fire
    $index = makeDiagnosticsNullIndexCache($this->diagnosticsRoot);
    [$server, $protocol, $out] = makeServerWithNotifier($index);

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => [
            'textDocument' => [
                'uri' => 'file:///app/Clean.php',
                'text' => "<?php\n// no config or translation calls here\n\$x = 1 + 1;\n",
            ],
        ],
    ]));

    $notifications = capturePublishedDiagnostics($out);
    expect($notifications)->not->toBeEmpty()
        ->and($notifications[0]['params']['diagnostics'])->toBe([]);
});

it('sets source to "marko-lsp" on every emitted diagnostic', function (): void {
    $index = makeDiagnosticsNullIndexCache($this->diagnosticsRoot);
    [$server, $protocol, $out] = makeServerWithNotifier($index);

    $protocol->handleMessage(json_encode([
        'jsonrpc' => '2.0',
        'method' => 'textDocument/didOpen',
        'params' => [
            'textDocument' => [
                'uri' => 'file:///app/Test.php',
                'text' => "<?php\nfunction demo(\\Marko\\Config\\ConfigRepositoryInterface \$config): void\n{\n    \$config->get('unknown.key');\n}\n",
            ],
        ],
    ]));

    $notifications = capturePublishedDiagnostics($out);
    expect($notifications)->not->toBeEmpty()
        ->and($notifications[0]['params']['diagnostics'])->not->toBeEmpty();

    foreach ($notifications[0]['params']['diagnostics'] as $diag) {
        expect($diag['source'])->toBe('marko-lsp');
    }
});
