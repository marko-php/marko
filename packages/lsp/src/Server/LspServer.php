<?php

declare(strict_types=1);

namespace Marko\Lsp\Server;

use JsonException;
use Marko\CodeIndexer\Exceptions\IndexCacheException;
use Marko\Lsp\Features\AttributeFeature;
use Marko\Lsp\Features\CodeLensFeature;
use Marko\Lsp\Features\ConfigKeyFeature;
use Marko\Lsp\Features\TemplateFeature;
use Marko\Lsp\Features\TranslationFeature;
use Marko\Lsp\Protocol\LspProtocol;

class LspServer
{
    private const string SERVER_NAME = 'marko-lsp';

    private const string SERVER_VERSION = '1.0.0';

    private bool $initialized = false;

    private bool $shuttingDown = false;

    public function __construct(
        private LspProtocol $protocol,
        private DocumentStore $documents,
        private AttributeFeature $attributes,
        private CodeLensFeature $codeLens,
        private ConfigKeyFeature $configKeys,
        private TemplateFeature $templates,
        private TranslationFeature $translations,
        private ?DiagnosticsNotifier $notifier = null,
    ) {
        $this->registerHandlers();
    }

    /** @throws JsonException */
    public function serve(): void
    {
        $this->protocol->serve();
    }

    private function registerHandlers(): void
    {
        $this->protocol->registerMethod('initialize', $this->initialize(?));
        $this->protocol->registerMethod('initialized', fn (array $params) => null);
        $this->protocol->registerMethod('shutdown', fn (array $params) => $this->shutdown());
        $this->protocol->registerMethod('textDocument/didOpen', $this->didOpen(?));
        $this->protocol->registerMethod('textDocument/didChange', $this->didChange(?));
        $this->protocol->registerMethod('textDocument/didClose', $this->didClose(?));
        $this->protocol->registerMethod('textDocument/completion', $this->completion(?));
        $this->protocol->registerMethod('textDocument/definition', $this->definition(?));
        $this->protocol->registerMethod('textDocument/hover', $this->hover(?));
        $this->protocol->registerMethod('textDocument/diagnostic', $this->diagnostic(?));
        $this->protocol->registerMethod(
            'textDocument/codeLens',
            $this->codeLensRequest(?),
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function initialize(
        array $params,
    ): array {
        $this->initialized = true;

        return [
            'capabilities' => [
                'textDocumentSync' => 1,
                'completionProvider' => [
                    'triggerCharacters' => ['"', "'", ':', '.', '(', '[', '/', '\\'],
                    'resolveProvider' => false,
                ],
                'definitionProvider' => true,
                'hoverProvider' => true,
                'codeLensProvider' => [
                    'resolveProvider' => false,
                ],
                'diagnosticProvider' => [
                    'interFileDependencies' => false,
                    'workspaceDiagnostics' => false,
                ],
            ],
            'serverInfo' => [
                'name' => self::SERVER_NAME,
                'version' => self::SERVER_VERSION,
            ],
        ];
    }

    public function shutdown(): null
    {
        $this->shuttingDown = true;

        return null;
    }

    public function isInitialized(): bool
    {
        return $this->initialized;
    }

    public function isShuttingDown(): bool
    {
        return $this->shuttingDown;
    }

    /**
     * @param array<string, mixed> $params
     * @throws IndexCacheException|JsonException
     */
    private function didOpen(
        array $params,
    ): null {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = (string) ($params['textDocument']['text'] ?? '');
        $this->documents->open($uri, $text);
        $this->publishDiagnosticsFor($uri, $text);

        return null;
    }

    /**
     * @param array<string, mixed> $params
     * @throws IndexCacheException|JsonException
     */
    private function didChange(
        array $params,
    ): null {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $changes = $params['contentChanges'] ?? [];

        if (!is_array($changes)) {
            return null;
        }

        foreach ($changes as $change) {
            if (
                is_array($change)
                && !isset($change['range'])
            ) {
                $this->documents->update($uri, (string) ($change['text'] ?? ''));
            }
        }

        $text = $this->documents->get($uri) ?? '';
        $this->publishDiagnosticsFor($uri, $text);

        return null;
    }

    /** @param array<string, mixed> $params */
    private function didClose(
        array $params,
    ): null {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $this->documents->close($uri);

        return null;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{isIncomplete: bool, items: list<array<string, mixed>>}
     * @throws IndexCacheException
     */
    private function completion(
        array $params,
    ): array {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);
        $lineText = $this->documents->lineAt($uri, $line);

        $items = [];

        $configPartial = $this->configKeys->detectContext($lineText, $character);

        if ($configPartial !== null) {
            $items = array_merge($items, $this->configKeys->complete($configPartial));
        }

        $translationPartial = $this->translations->detectContext($lineText, $character);

        if ($translationPartial !== null) {
            $items = array_merge($items, $this->translations->complete($translationPartial));
        }

        $templatePartial = $this->templates->detectContext($lineText, $character);

        if ($templatePartial !== null) {
            $items = array_merge($items, $this->templates->complete($templatePartial));
        }

        $items = array_merge(
            $items,
            $this->attributes->complete($this->documents->get($uri) ?? '', $line, $character),
        );

        return ['isIncomplete' => false, 'items' => $items];
    }

    /**
     * Resolve "go to definition" by extracting the quoted string under the cursor
     * and asking each feature in turn. Returns the first non-null Location, or null.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     * @throws IndexCacheException
     */
    private function definition(
        array $params,
    ): ?array {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);

        $symbol = $this->documents->quotedStringAt($uri, $line, $character);

        if (
            $symbol === null
            || $symbol === ''
        ) {
            return null;
        }

        return $this->configKeys->gotoDefinition($symbol)
            ?? $this->templates->gotoDefinition($symbol)
            ?? $this->translations->gotoDefinition($symbol);
    }

    /**
     * Resolve "hover" content by extracting the quoted string under the cursor and
     * asking each feature in turn. Returns the first non-null markdown blob wrapped
     * as an LSP Hover, or null.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     * @throws IndexCacheException
     */
    private function hover(
        array $params,
    ): ?array {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $line = (int) ($params['position']['line'] ?? 0);
        $character = (int) ($params['position']['character'] ?? 0);

        $symbol = $this->documents->quotedStringAt($uri, $line, $character);

        if (
            $symbol === null
            || $symbol === ''
        ) {
            return null;
        }

        $markdown = $this->configKeys->hover($symbol)
            ?? $this->templates->hover($symbol)
            ?? $this->translations->hover($symbol);

        if ($markdown === null) {
            return null;
        }

        return ['contents' => ['kind' => 'markdown', 'value' => $markdown]];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{kind: string, items: list<array<string, mixed>>}
     * @throws IndexCacheException
     */
    private function diagnostic(
        array $params,
    ): array {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = $this->documents->get($uri) ?? '';

        return [
            'kind' => 'full',
            'items' => array_merge(
                $this->configKeys->diagnostics($text),
                $this->templates->diagnostics($text),
                $this->translations->diagnostics($text),
                $this->attributes->diagnostics($text),
            ),
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     * @throws IndexCacheException
     */
    private function codeLensRequest(
        array $params,
    ): array {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $text = $this->documents->get($uri) ?? '';

        return $this->codeLens->lenses($text);
    }

    /**
     * Aggregate diagnostics from all features and publish a single
     * textDocument/publishDiagnostics notification for the given URI.
     *
     * @throws IndexCacheException|JsonException
     */
    private function publishDiagnosticsFor(
        string $uri,
        string $text,
    ): void {
        if ($this->notifier === null) {
            return;
        }

        $diagnostics = array_merge(
            $this->configKeys->diagnostics($text),
            $this->templates->diagnostics($text),
            $this->translations->diagnostics($text),
            $this->attributes->diagnostics($text),
        );

        $this->notifier->publish($uri, $diagnostics);
    }
}
