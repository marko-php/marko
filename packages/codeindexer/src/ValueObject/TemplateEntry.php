<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\ValueObject;

readonly class TemplateEntry
{
    /**
     * @param bool $usesAppEngine Whether the file is of the engine the app renders; false on every entry when the app's engine is not known
     */
    public function __construct(
        public string $moduleName,
        public string $templateName,
        public string $absolutePath,
        public string $extension,
        public ?string $templatesFor = null,
        public string $source = '',
        public bool $usesAppEngine = false,
    ) {}

    /**
     * This entry marked for the extension the app renders (".latte"), or this
     * very entry when the mark does not change.
     */
    public function markedForExtension(
        ?string $viewExtension,
    ): self {
        $usesAppEngine = '.' . $this->extension === $viewExtension;

        return $usesAppEngine === $this->usesAppEngine
            ? $this
            : clone($this, ['usesAppEngine' => $usesAppEngine]);
    }

    /**
     * Whether a template name as written in code ("module::path") refers to this entry.
     * The rule is the one ModuleTemplateResolver applies.
     */
    public function matches(
        string $template,
    ): bool {
        if (!str_contains($template, '::')) {
            return $template === $this->templateName;
        }

        [$module, $path] = explode('::', $template, 2);

        return $path === $this->templateName
            && (
                $this->isInModule($module)
                || $this->suppliesFor($module)
            );
    }

    /**
     * The name people write: the short name of the templates_for target when
     * there is one, else of the module itself, then "::" and the template path.
     */
    public function qualifiedName(): string
    {
        return self::shortName($this->templatesFor ?? $this->moduleName) . '::' . $this->templateName;
    }

    /**
     * Whether the module is this entry's own, by full name (app/web) or short name (web).
     */
    public function isInModule(
        string $module,
    ): bool {
        return self::nameMatches($this->moduleName, $module);
    }

    /**
     * Whether the module is the one this entry's module supplies templates for (templates_for).
     */
    public function suppliesFor(
        string $module,
    ): bool {
        return $this->templatesFor !== null
            && self::nameMatches($this->templatesFor, $module);
    }

    private static function nameMatches(
        string $fullName,
        string $module,
    ): bool {
        return $fullName === $module
            || self::shortName($fullName) === $module;
    }

    private static function shortName(
        string $fullName,
    ): string {
        return array_last(explode('/', $fullName));
    }
}
