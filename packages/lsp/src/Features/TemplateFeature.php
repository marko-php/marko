<?php

declare(strict_types=1);

namespace Marko\Lsp\Features;

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Exceptions\IndexCacheException;
use Marko\CodeIndexer\ValueObject\TemplateEntry;
use Marko\CodeIndexer\Views\TemplateLookup;

readonly class TemplateFeature
{
    private const array RENDER_METHODS = ['render', 'renderToString'];

    public function __construct(
        private IndexCache $index,
        private TemplateLookup $lookup = new TemplateLookup(),
    ) {}

    /**
     * Detects whether the cursor is inside the first string argument of a render call.
     * Returns the text typed so far, or null if not in such context.
     */
    public function detectContext(
        string $lineText,
        int $col,
    ): ?string {
        $prefix = substr($lineText, 0, $col);
        $pattern = '/->\s*(?:' . implode('|', self::RENDER_METHODS) . ')\s*\(\s*[\'"]([^\'"]*)$/';

        if (preg_match($pattern, $prefix, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * @return list<array{label: string, kind: int, detail: string, insertText: string}>
     * @throws IndexCacheException
     */
    public function complete(
        string $partial,
    ): array {
        $items = [];
        $offered = [];
        $templates = $this->index->getTemplates();
        $byTemplateName = [];

        foreach ($templates as $t) {
            $byTemplateName[$t->templateName][] = $t;
        }

        foreach ($templates as $t) {
            $fullName = $t->qualifiedName();

            if (isset($offered[$fullName])) {
                continue;
            }

            if (
                $partial !== ''
                && !str_starts_with($fullName, $partial)
                && !str_starts_with(
                    $t->templateName,
                    $partial,
                )
            ) {
                continue;
            }

            $offered[$fullName] = true;
            $items[] = [
                'label' => $fullName,
                'kind' => 17,
                'detail' => $this->lookup->find($byTemplateName[$t->templateName], $fullName)[0]->absolutePath,
                'insertText' => $fullName,
            ];
        }

        return $items;
    }

    /**
     * @return ?array{uri: string, range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}}
     * @throws IndexCacheException
     */
    public function gotoDefinition(
        string $template,
    ): ?array {
        $found = $this->lookup->find($this->index->getTemplates(), $template)[0] ?? null;

        if ($found === null) {
            return null;
        }

        return [
            'uri' => 'file://' . $found->absolutePath,
            'range' => [
                'start' => ['line' => 0, 'character' => 0],
                'end' => ['line' => 0, 'character' => 0],
            ],
        ];
    }

    /**
     * Markdown hover content for a template, or null if unknown.
     *
     * @throws IndexCacheException
     */
    public function hover(
        string $template,
    ): ?string {
        $found = $this->lookup->find($this->index->getTemplates(), $template)[0] ?? null;

        if ($found === null) {
            return null;
        }

        return "**{$found->qualifiedName()}** _{$found->extension}_\n\nFile: `$found->absolutePath`";
    }

    /**
     * @return list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, severity: int, message: string, code: string}>
     * @throws IndexCacheException
     */
    public function diagnostics(
        string $documentText,
    ): array {
        $templates = $this->index->getTemplates();

        $diagnostics = [];
        $lines = explode("\n", $documentText);

        foreach ($lines as $lineNum => $line) {
            $pattern = '/->\s*(?:' . implode('|', self::RENDER_METHODS) . ')\s*\(\s*[\'"]([^\'"]+)[\'"]/';

            if (preg_match_all($pattern, $line, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[1] as [$tpl, $offset]) {
                    if ($this->lookup->find($templates, $tpl) !== []) {
                        continue;
                    }

                    $diagnostics[] = [
                        'range' => [
                            'start' => ['line' => $lineNum, 'character' => $offset],
                            'end' => ['line' => $lineNum, 'character' => $offset + strlen($tpl)],
                        ],
                        'severity' => 1,
                        'message' => "Template not found: $tpl",
                        'code' => 'marko.template.not_found',
                    ];
                }
            }
        }

        return $diagnostics;
    }

    /**
     * @return list<string>
     * @throws IndexCacheException
     */
    public function suggestSimilar(
        string $template,
        int $max = 3,
    ): array {
        $candidates = array_values(array_unique(array_map(
            fn (TemplateEntry $t): string => $t->qualifiedName(),
            $this->index->getTemplates(),
        )));

        $scored = array_map(fn (string $c) => ['name' => $c, 'distance' => levenshtein($template, $c)], $candidates);
        usort($scored, fn (array $a, array $b) => $a['distance'] <=> $b['distance']);

        return array_map(fn (array $s) => $s['name'], array_slice($scored, 0, $max));
    }
}
