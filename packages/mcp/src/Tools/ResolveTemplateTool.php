<?php

declare(strict_types=1);

namespace Marko\Mcp\Tools;

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\ValueObject\TemplateEntry;
use Marko\CodeIndexer\Views\TemplateLookup;

readonly class ResolveTemplateTool implements ToolHandlerInterface
{
    public function __construct(
        private IndexCache $index,
        private TemplateLookup $lookup = new TemplateLookup(),
    ) {}

    public static function definition(
        IndexCache $index,
    ): ToolDefinition {
        return new ToolDefinition(
            name: 'resolve_template',
            description: "Find the absolute file path for a template using 'module::template/path' syntax",
            inputSchema: [
                'type' => 'object',
                'properties' => ['template' => ['type' => 'string']],
                'required' => ['template'],
            ],
            handler: new self($index),
        );
    }

    public function handle(
        array $arguments,
    ): array {
        $template = (string) $arguments['template'];
        $parts = explode('::', $template, 2);

        if (count($parts) !== 2) {
            return [
                'content' => [['type' => 'text', 'text' => "Invalid template format. Expected 'module::template/path'."]],
                'isError' => true,
            ];
        }

        $module = $parts[0];

        $templates = $this->index->getTemplates();
        $found = $this->lookup->find($templates, $template)[0] ?? null;

        if ($found !== null) {
            return ['content' => [['type' => 'text', 'text' => "Template found: $found->absolutePath"]]];
        }

        $available = array_filter(
            $templates,
            fn (TemplateEntry $entry): bool => $entry->isInModule($module)
                || $entry->suppliesFor($module),
        );
        $names = array_unique(array_map(fn (TemplateEntry $entry): string => $entry->templateName, $available));

        return [
            'content' => [['type' => 'text', 'text' => "Template not found: $template\nAvailable in module '$module': " . implode(
                ', ',
                $names,
            )]],
            'isError' => true,
        ];
    }
}
