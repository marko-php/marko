<?php

declare(strict_types=1);

namespace Marko\Admin\Discovery;

use Marko\Admin\Attributes\DashboardWidget;
use Marko\Admin\Contracts\DashboardWidgetInterface;
use Marko\Admin\Exceptions\AdminException;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use ReflectionClass;
use ReflectionException;

readonly class DashboardWidgetDiscovery
{
    public function __construct(
        private ClassFileParser $classFileParser = new ClassFileParser(),
    ) {}

    /**
     * Parse every #[DashboardWidget] class across the given modules, in module order.
     *
     * @param array<ModuleManifest> $modules
     * @return array<int, DashboardWidgetDefinition>
     * @throws AdminException|ModuleException|ReflectionException
     */
    public function discoverAll(
        array $modules,
    ): array {
        /** @var array<string, DashboardWidgetDefinition> $definitions keyed by widget id */
        $definitions = [];

        foreach ($modules as $module) {
            foreach ($this->discoverInModule($module) as $className) {
                $definition = $this->parseDashboardWidgetClass($className);
                $existing = $definitions[$definition->id] ?? null;

                if ($existing !== null) {
                    throw AdminException::duplicateWidget(
                        id: $definition->id,
                        existingClass: $existing->className,
                        duplicateClass: $className,
                    );
                }

                $definitions[$definition->id] = $definition;
            }
        }

        return array_values($definitions);
    }

    /**
     * Discover every class marked with #[DashboardWidget] in a module's src directory.
     *
     * A cheap text match selects candidate files: a file must contain an attribute ("#[") and
     * mention "DashboardWidget" (case-insensitively, as PHP class names are), which covers the
     * imported, fully-qualified, aliased and grouped spellings of the attribute. Every class a
     * candidate declares is then loaded and confirmed with reflection, so files that only mention
     * the attribute (in a comment, or via a longer attribute name such as #[DashboardWidgetFilter])
     * are skipped. A class that really carries the attribute is always reported, even when it is
     * invalid, so parseDashboardWidgetClass() can fail loudly on it.
     *
     * @return array<int, class-string> Dashboard widget class names, in file order
     * @throws ModuleException
     */
    public function discoverInModule(
        ModuleManifest $manifest,
    ): array {
        $widgetClasses = [];

        foreach ($this->classFileParser->findPhpFilesWithAttributes($manifest->path . '/src') as $file) {
            $filePath = $file->getPathname();
            $content = $this->classFileParser->readSource($filePath);

            if (
                !str_contains($content, '#[')
                || stripos($content, 'DashboardWidget') === false
            ) {
                continue;
            }

            foreach ($this->classFileParser->extractClassNames($filePath) as $className) {
                if ($this->declaresDashboardWidget($filePath, $className)) {
                    /** @var class-string $className */
                    $widgetClasses[] = $className;
                }
            }
        }

        return $widgetClasses;
    }

    /**
     * @throws ModuleException
     */
    private function declaresDashboardWidget(
        string $filePath,
        string $className,
    ): bool {
        if (!$this->classFileParser->loadClass($filePath, $className)) {
            return false;
        }

        /** @var class-string $className */
        return (new ReflectionClass($className))->getAttributes(DashboardWidget::class) !== [];
    }

    /**
     * @param class-string $className
     * @throws AdminException|ReflectionException
     */
    public function parseDashboardWidgetClass(
        string $className,
    ): DashboardWidgetDefinition {
        $reflection = new ReflectionClass($className);
        $widgetAttributes = $reflection->getAttributes(DashboardWidget::class);

        if ($widgetAttributes === []) {
            throw AdminException::missingWidgetAttribute($className);
        }

        if (!$reflection->implementsInterface(DashboardWidgetInterface::class)) {
            throw AdminException::widgetMustImplementInterface($className);
        }

        $widgetAttribute = $widgetAttributes[0]->newInstance();

        return new DashboardWidgetDefinition(
            $className,
            $widgetAttribute->id,
            $widgetAttribute->label,
            $widgetAttribute->permission,
            $widgetAttribute->sortOrder,
        );
    }
}
