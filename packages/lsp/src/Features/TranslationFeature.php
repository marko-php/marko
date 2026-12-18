<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Exceptions\IndexCacheException;
use Marko\CodeIndexer\ValueObject\ModuleInfo;

readonly class TranslationFeature
{
    private const array TRANSLATOR_METHODS = ['get', 'choice'];

    /** Methods only the translator has: checked on any receiver */
    private const array TRANSLATOR_ONLY_METHODS = ['choice'];

    /** Receivers whose `get` call reads a translation key */
    private const array TRANSLATOR_TYPES = [
        'Marko\Translation\Contracts\TranslatorInterface',
        'Marko\Translation\Translator',
    ];

    public function __construct(
        private IndexCache $index,
        private string $defaultLocale = 'en',
        private ReceiverCalls $calls = new ReceiverCalls(),
    ) {}

    /**
     * Detects whether the cursor is inside a translator method string literal.
     * Returns the partial key typed so far, or null if not in such context.
     */
    public function detectContext(
        string $lineText,
        int $col,
    ): ?string {
        $prefix = substr($lineText, 0, $col);
        $pattern = '/->\s*(' . implode('|', self::TRANSLATOR_METHODS) . ')\s*\(\s*[\'"]([^\'"]*)$/';

        if (preg_match($pattern, $prefix, $m)) {
            return $m[2];
        }

        return null;
    }

    /**
     * Returns LSP completion items filtered to the default locale to avoid duplicates.
     *
     * @return list<array{label: string, kind: int, detail: string, documentation: string, insertText: string}>
     * @throws IndexCacheException
     */
    public function complete(
        string $partial,
    ): array {
        $items = [];

        foreach ($this->index->getTranslationKeys() as $entry) {
            if ($entry->locale !== $this->defaultLocale) {
                continue;
            }

            $fullKey = $entry->reference();

            if (
                $partial !== ''
                && !str_starts_with($fullKey, $partial)
            ) {
                continue;
            }

            $items[] = [
                'label' => $fullKey,
                'kind' => 14,
                'detail' => "[$entry->locale] $entry->group",
                'documentation' => "From module: $entry->module\nFile: $entry->file:$entry->line",
                'insertText' => $fullKey,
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
        $match = null;

        foreach ($this->index->getTranslationKeys() as $entry) {
            if ($entry->reference() !== $key) {
                continue;
            }

            if ($entry->locale === $this->defaultLocale) {
                $match = $entry;

                break;
            }

            $match ??= $entry;
        }

        if ($match === null) {
            return null;
        }

        return [
            'uri' => 'file://' . $match->file,
            'range' => [
                'start' => ['line' => max(0, $match->line - 1), 'character' => 0],
                'end' => ['line' => max(0, $match->line - 1), 'character' => 0],
            ],
        ];
    }

    /**
     * Markdown hover content for a translation key, or null if unknown.
     * Lists every locale that defines the key.
     *
     * @throws IndexCacheException
     */
    public function hover(
        string $key,
    ): ?string {
        $matches = [];

        foreach ($this->index->getTranslationKeys() as $entry) {
            if ($entry->reference() === $key) {
                $matches[$entry->locale] = "$entry->file:$entry->line";
            }
        }

        if ($matches === []) {
            return null;
        }

        $lines = ["**$key**", '', 'Defined in:'];

        foreach ($matches as $locale => $location) {
            $lines[] = "- _{$locale}_: `$location`";
        }

        return implode("\n", $lines);
    }

    /**
     * Returns diagnostics for translation keys missing from the default locale.
     *
     * @return list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, severity: int, message: string, code: string}>
     * @throws IndexCacheException
     */
    public function diagnostics(
        string $documentText,
    ): array {
        $known = [];

        foreach ($this->index->getTranslationKeys() as $entry) {
            if ($entry->locale !== $this->defaultLocale) {
                continue;
            }

            $known[] = $entry->reference();
        }

        $diagnostics = [];
        $moduleNames = null;

        foreach ($this->calls->find($documentText, self::TRANSLATOR_ONLY_METHODS, self::TRANSLATOR_TYPES) as $call) {
            $key = $call['key'];

            if (in_array($key, $known, true)) {
                continue;
            }

            $namespace = $this->namespaceOf($key);

            if ($namespace !== null) {
                $moduleNames ??= array_map(
                    fn (ModuleInfo $module): string => $module->shortName(),
                    $this->index->getModules(),
                );

                if (!in_array($namespace, $moduleNames, true)) {
                    continue;
                }
            }

            $diagnostics[] = [
                'range' => [
                    'start' => ['line' => $call['line'], 'character' => $call['character']],
                    'end' => ['line' => $call['line'], 'character' => $call['character'] + strlen($key)],
                ],
                'severity' => 1,
                'message' => "Unknown translation key: $key",
                'code' => 'marko.translation.unknown_key',
            ];
        }

        return $diagnostics;
    }

    private function namespaceOf(
        string $key,
    ): ?string {
        $position = strpos($key, '::');

        return $position === false ? null : substr($key, 0, $position);
    }

    /**
     * @return list<string>
     * @throws IndexCacheException
     */
    public function suggestSimilar(
        string $key,
        int $max = 3,
    ): array {
        $candidates = [];

        foreach ($this->index->getTranslationKeys() as $entry) {
            if ($entry->locale !== $this->defaultLocale) {
                continue;
            }

            $candidates[] = $entry->reference();
        }

        $scored = array_map(fn (string $c) => ['key' => $c, 'distance' => levenshtein($key, $c)], $candidates);
        usort($scored, fn (array $a, array $b) => $a['distance'] <=> $b['distance']);

        return array_map(fn (array $s) => $s['key'], array_slice($scored, 0, $max));
    }
}
