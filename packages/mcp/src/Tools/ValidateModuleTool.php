<?php

declare(strict_types=1);

namespace Marko\Mcp\Tools;

use Marko\CodeIndexer\Cache\IndexCache;
use Marko\CodeIndexer\Exceptions\IndexCacheException;

readonly class ValidateModuleTool implements ToolHandlerInterface
{
    public function __construct(private IndexCache $index) {}

    public static function definition(
        IndexCache $index,
    ): ToolDefinition {
        return new ToolDefinition(
            name: 'validate_module',
            description: 'Run consistency checks on a Marko module and return diagnostics',
            inputSchema: [
                'type' => 'object',
                'properties' => ['module' => ['type' => 'string']],
                'required' => ['module'],
            ],
            handler: new self($index),
        );
    }

    /** @throws IndexCacheException */
    public function handle(
        array $arguments,
    ): array {
        $moduleName = (string) $arguments['module'];
        $module = null;

        foreach ($this->index->getModules() as $m) {
            if ($m->name === $moduleName) {
                $module = $m;
                break;
            }
        }

        if ($module === null) {
            return [
                'content' => [['type' => 'text', 'text' => "Module not found in index: $moduleName"]],
                'isError' => true,
            ];
        }

        $diagnostics = [];

        if (!is_file($module->path . '/composer.json')) {
            $diagnostics[] = [
                'severity' => 'error',
                'message' => 'composer.json not found',
                'file' => $module->path . '/composer.json',
                'line' => 0,
                'suggestion' => 'Add composer.json declaring marko-module type',
            ];
        }

        $namespacePrefix = rtrim($module->namespace, '\\') . '\\';
        $groups = [];

        foreach ($this->index->getPlugins() as $plugin) {
            if (
                !$plugin->sortOrderKnown
                || $plugin->target === ''
            ) {
                continue;
            }

            $key = $plugin->type . '|' . $plugin->target . '|' . $plugin->method . '|' . $plugin->sortOrder;
            $groups[$key][] = $plugin;
        }

        foreach ($groups as $group) {
            $classes = array_values(array_unique(array_map(fn ($p) => $p->class, $group)));

            if (
                count($classes) > 1
                && array_any($classes, fn ($class) => str_starts_with($class, $namespacePrefix))
            ) {
                $first = $group[0];
                $classNames = implode(' and ', $classes);
                $diagnostics[] = [
                    'severity' => 'error',
                    'message' => "Plugins have conflicting sort order ($first->sortOrder) for $first->type hook on '$first->target::$first->method()': " . $classNames,
                    'file' => $module->path,
                    'line' => 0,
                    'suggestion' => 'Change the sortOrder on one of the plugins. The application does not boot while they are equal.',
                ];
            }
        }

        $modulePrefs = array_filter(
            $this->index->getPreferences(),
            fn ($p) => $p->module === $moduleName,
        );

        foreach ($modulePrefs as $p) {
            if (
                !class_exists($p->implementation)
                && !interface_exists($p->implementation)
            ) {
                $diagnostics[] = [
                    'severity' => 'error',
                    'message' => "Preference implementation does not exist: $p->implementation",
                    'file' => $module->path,
                    'line' => 0,
                    'suggestion' => 'Verify the class name spelling or ensure the file is autoloaded',
                ];
            }
        }

        if ($diagnostics === []) {
            return ['content' => [['type' => 'text', 'text' => "Module $moduleName: no issues found."]]];
        }

        $text = "Diagnostics for $moduleName:\n";

        foreach ($diagnostics as $d) {
            $text .= "- [{$d['severity']}] {$d['message']} ({$d['file']}:{$d['line']})\n  → {$d['suggestion']}\n";
        }

        return ['content' => [['type' => 'text', 'text' => $text]]];
    }
}
