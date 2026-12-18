<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Exceptions\IndexCacheException;
use Marko\CodeIndexer\ValueObject\ConfigKeyEntry;

readonly class ConfigKeyFeature
{
    private const array CONFIG_GETTER_METHODS = ['get', ...self::CONFIG_ONLY_METHODS];

    /** Typed getters only the config repository has: checked on any receiver */
    private const array CONFIG_ONLY_METHODS = ['getString', 'getInt', 'getBool', 'getFloat', 'getArray'];

    /** Receivers whose `get` call reads a config key */
    private const array CONFIG_TYPES = [
        'Marko\Config\ConfigRepositoryInterface',
        'Marko\Config\ConfigRepository',
    ];

    public function __construct(
        private IndexCache $index,
        private ReceiverCalls $calls = new ReceiverCalls(),
    ) {}

    /**
     * Detects whether the cursor is inside a config getter string literal.
     * Returns the partial key typed so far, or null if not in such context.
     */
    public function detectContext(
        string $lineText,
        int $col,
    ): ?string {
        $prefix = substr($lineText, 0, $col);
        $pattern = '/->\s*(' . implode('|', self::CONFIG_GETTER_METHODS) . ')\s*\(\s*[\'"]([^\'"]*)$/';

        if (preg_match($pattern, $prefix, $m)) {
            return $m[2];
        }

        return null;
    }

    /**
     * Returns LSP completion items.
     *
     * @return list<array{label: string, kind: int, detail: string, documentation: string, insertText: string}>
     * @throws IndexCacheException
     */
    public function complete(
        string $partial,
    ): array {
        $items = [];

        foreach ($this->index->getConfigKeys() as $entry) {
            if (
                $partial !== ''
                && !str_starts_with($entry->key, $partial)
            ) {
                continue;
            }

            $items[] = [
                'label' => $entry->key,
                'kind' => 14,
                'detail' => $entry->type . ' = ' . var_export($entry->defaultValue, true),
                'documentation' => "From module: $entry->module\nFile: $entry->file:$entry->line",
                'insertText' => $entry->key,
            ];
        }

        return $items;
    }

    /**
     * @return ?array{uri: string, range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}}
     * @throws IndexCacheException
     */
    public function gotoDefinition(
        string $key,
    ): ?array {
        foreach ($this->index->getConfigKeys() as $entry) {
            if ($entry->key === $key) {
                return [
                    'uri' => 'file://' . $entry->file,
                    'range' => [
                        'start' => ['line' => max(0, $entry->line - 1), 'character' => 0],
                        'end' => ['line' => max(0, $entry->line - 1), 'character' => 0],
                    ],
                ];
            }
        }

        return null;
    }

    /**
     * Markdown hover content for a config key, or null if the key is unknown.
     *
     * @throws IndexCacheException
     */
    public function hover(
        string $key,
    ): ?string {
        foreach ($this->index->getConfigKeys() as $entry) {
            if ($entry->key !== $key) {
                continue;
            }

            $default = var_export($entry->defaultValue, true);

            return "**$entry->key** _{$entry->type}_\n\nDefault: `$default`\n\nSource: `$entry->module` (`$entry->file:$entry->line`)";
        }

        return null;
    }

    /**
     * Returns diagnostics for unknown config keys in the document.
     *
     * @return list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, severity: int, message: string, code: string}>
     * @throws IndexCacheException
     */
    public function diagnostics(
        string $documentText,
    ): array {
        $keys = $this->index->getConfigKeys();
        $known = array_map(fn (ConfigKeyEntry $e) => $e->key, $keys);
        $lookup = new ConfigKeyLookup($keys, $this->index->getConfigFiles());
        $checked = array_column($this->calls->find($documentText, ['has'], []), 'key');
        $diagnostics = [];

        foreach ($this->calls->find($documentText, self::CONFIG_ONLY_METHODS, self::CONFIG_TYPES) as $call) {
            $key = $call['key'];

            if (
                $lookup->mayExist($key)
                || in_array($key, $checked, true)
            ) {
                continue;
            }

            if (preg_match('/^scopes\.[^.]+\.(.+)$/', $key, $cm)) {
                $defaultEquivalent = 'default.' . $cm[1];

                if (in_array($defaultEquivalent, $known, true)) {
                    continue;
                }
            }

            $diagnostics[] = [
                'range' => [
                    'start' => ['line' => $call['line'], 'character' => $call['character']],
                    'end' => ['line' => $call['line'], 'character' => $call['character'] + strlen($key)],
                ],
                'severity' => 1,
                'message' => "Unknown config key: $key",
                'code' => 'marko.config.unknown_key',
            ];
        }

        return $diagnostics;
    }

    /**
     * @return list<string>
     * @throws IndexCacheException
     */
    public function suggestSimilar(
        string $key,
        int $max = 3,
    ): array {
        $candidates = array_map(fn (ConfigKeyEntry $e) => $e->key, $this->index->getConfigKeys());
        $scored = array_map(fn (string $c) => ['key' => $c, 'distance' => levenshtein($key, $c)], $candidates);
        usort($scored, fn (array $a, array $b) => $a['distance'] <=> $b['distance']);

        return array_map(fn (array $s) => $s['key'], array_slice($scored, 0, $max));
    }
}
