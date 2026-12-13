<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Views;

use Marko\CodeIndexer\ValueObject\TemplateEntry;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;

readonly class TemplateLookup
{
    public function __construct(
        private ModulePriority $modulePriority = new ModulePriority(),
    ) {}

    /**
     * The templates a name refers to, the one the renderer picks first. A file of
     * the engine the app renders comes before one of another engine; the other
     * engine's file is still returned when it is the only one.
     *
     * @param list<TemplateEntry> $templates In the order of IndexCache::getTemplates(), strongest module first
     * @return list<TemplateEntry>
     */
    public function find(
        array $templates,
        string $template,
    ): array {
        $matches = array_values(array_filter(
            $templates,
            fn (TemplateEntry $entry): bool => $entry->matches($template),
        ));

        $module = str_contains($template, '::') ? explode('::', $template, 2)[0] : '';

        usort(
            $matches,
            fn (TemplateEntry $a, TemplateEntry $b): int => $this->rank($b, $module) <=> $this->rank($a, $module),
        );

        return $matches;
    }

    /**
     * Higher is stronger: the engine of the app (the renderer fixes the extension
     * before it looks at any module), then the module a full name (vendor/package)
     * names exactly, then the source tier, then a match by module name before one
     * only through templates_for.
     *
     * @return array{bool, bool, int, bool}
     */
    private function rank(
        TemplateEntry $entry,
        string $module,
    ): array {
        return [
            $entry->usesAppEngine,
            str_contains($module, '/')
                && $entry->moduleName === $module,
            $this->tier($entry),
            $this->isNamed($entry, $module),
        ];
    }

    /**
     * A plain template name has no module, so every module counts as named.
     */
    private function isNamed(
        TemplateEntry $entry,
        string $module,
    ): bool {
        return $module === ''
            || $entry->isInModule($module);
    }

    private function tier(
        TemplateEntry $entry,
    ): int {
        return $this->modulePriority->tier(
            new ModuleManifest(name: $entry->moduleName, version: '', source: $entry->source),
        );
    }
}
