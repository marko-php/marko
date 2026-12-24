<?php

declare(strict_types=1);

namespace Marko\View;

use FilesystemIterator;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;
use Marko\Core\Module\ModuleRepositoryInterface;
use Marko\View\Exceptions\InvalidTemplateException;
use Marko\View\Exceptions\TemplateNotFoundException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

readonly class ModuleTemplateResolver implements TemplateResolverInterface
{
    private const string VIEWS_DIRECTORY = '/resources/views/';

    private const string MODULE_NAME_PATTERN = '/^[A-Za-z0-9_.\-]+(?:\/[A-Za-z0-9_.\-]+)?$/';

    private const string PATH_SEGMENT_PATTERN = '/^[A-Za-z0-9_.\-]+$/';

    /**
     * Modules grouped by source tier, strongest tier first and, within a tier,
     * the module that loads later first. Ordered once, because every include
     * runs the search.
     *
     * @var list<list<ModuleManifest>>
     */
    private array $modulesByTier;

    public function __construct(
        private ModuleRepositoryInterface $moduleRepository,
        private ViewConfig $viewConfig,
        ModulePriority $modulePriority = new ModulePriority(),
    ) {
        $tiers = [];

        foreach (array_reverse($modulePriority->order($moduleRepository->all())) as $module) {
            $tiers[$modulePriority->tier($module)][] = $module;
        }

        $this->modulesByTier = array_values($tiers);
    }

    /**
     * @throws InvalidTemplateException|TemplateNotFoundException
     */
    public function resolve(
        string $template,
    ): string {
        $candidates = $this->getCandidates($template);

        foreach ($candidates as [$viewsDirectory, $path]) {
            if (file_exists($path)) {
                $this->assertWithinViewsDirectory($template, $path, $viewsDirectory);

                return $path;
            }
        }

        throw TemplateNotFoundException::forTemplate(
            templateName: $template,
            searchedPaths: array_column($candidates, 1),
        );
    }

    /**
     * @throws InvalidTemplateException
     */
    public function getSearchedPaths(
        string $template,
    ): array {
        return array_column($this->getCandidates($template), 1);
    }

    /**
     * List every template name that resolve() accepts, module by module.
     *
     * A template is named after its module's short name (the part after the
     * vendor), or after the short name of the module it supplies templates for
     * (templates_for). Files whose path is not a valid template name are left
     * out, since resolve() would reject them.
     *
     * @return list<string>
     */
    public function all(): array
    {
        $extension = $this->viewConfig->extension();
        $names = [];

        foreach ($this->moduleRepository->all() as $module) {
            $viewsDirectory = $module->path . self::VIEWS_DIRECTORY;

            if (!is_dir($viewsDirectory)) {
                continue;
            }

            $moduleName = $this->shortModuleName($module);

            foreach ($this->templatePaths($viewsDirectory, $extension) as $templatePath) {
                if ($this->isValidTemplatePath($templatePath)) {
                    $names[$moduleName . '::' . $templatePath] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * Template paths (relative to the views directory, extension stripped), sorted.
     *
     * @return list<string>
     */
    private function templatePaths(
        string $viewsDirectory,
        string $extension,
    ): array {
        $paths = [];

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($viewsDirectory, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $relativePath = substr($file->getPathname(), strlen($viewsDirectory));

            if (
                !$file->isFile()
                || !str_ends_with($relativePath, $extension)
            ) {
                continue;
            }

            $paths[] = substr($relativePath, 0, -strlen($extension));
        }

        sort($paths);

        return $paths;
    }

    /**
     * The module name templates of this module are addressed by: the short name
     * of its templates_for target, or else its own short name.
     */
    private function shortModuleName(
        ModuleManifest $module,
    ): string {
        $templatesFor = $module->extra['marko']['templates_for'] ?? null;
        $parts = explode('/', is_string($templatesFor) ? $templatesFor : $module->name);

        return end($parts);
    }

    private function isValidTemplatePath(
        string $templatePath,
    ): bool {
        try {
            $this->validateTemplatePath($templatePath, $templatePath);
        } catch (InvalidTemplateException) {
            return false;
        }

        return true;
    }

    /**
     * Build the ordered list of candidate template files with the views directory each must stay inside.
     *
     * @return list<array{0: string, 1: string}> [viewsDirectory, path] pairs
     * @throws InvalidTemplateException
     */
    private function getCandidates(
        string $template,
    ): array {
        [$moduleName, $templatePath] = $this->parseTemplate($template);
        $extension = $this->viewConfig->extension();

        $candidates = [];

        foreach ($this->searchOrder($moduleName) as $module) {
            $viewsDirectory = $module->path . self::VIEWS_DIRECTORY;
            $candidates[] = [$viewsDirectory, $viewsDirectory . $templatePath . $extension];
        }

        return $candidates;
    }

    /**
     * The modules to search, strongest first. A full module name (vendor/package)
     * names one package, so the module with exactly that name comes first. The
     * rest follow by source tier: within a tier, the modules matched by name
     * before the modules that supply templates for it (templates_for), the
     * module that loads later first.
     *
     * @return list<ModuleManifest>
     */
    private function searchOrder(
        string $moduleName,
    ): array {
        $ordered = [];

        if (str_contains($moduleName, '/')) {
            foreach ($this->modulesByTier as $tier) {
                foreach ($tier as $module) {
                    if ($module->name === $moduleName) {
                        $ordered[spl_object_id($module)] = $module;
                    }
                }
            }
        }

        foreach ($this->modulesByTier as $tier) {
            $named = array_filter(
                $tier,
                fn (ModuleManifest $module): bool => $this->matchesModuleName($module->name, $moduleName),
            );
            $supplying = array_filter(
                $tier,
                fn (ModuleManifest $module): bool => $this->matchesTemplatesFor($module, $moduleName),
            );

            foreach ([...$named, ...$supplying] as $module) {
                $ordered[spl_object_id($module)] ??= $module;
            }
        }

        return array_values($ordered);
    }

    /**
     * Parse and validate a template name into module name and path.
     *
     * @return array{0: string, 1: string} [moduleName, templatePath]
     * @throws InvalidTemplateException
     */
    private function parseTemplate(
        string $template,
    ): array {
        if (str_contains($template, "\0")) {
            throw InvalidTemplateException::invalidName(templateName: $template, reason: 'it contains a NUL byte');
        }

        if (str_contains($template, '\\')) {
            throw InvalidTemplateException::invalidName(templateName: $template, reason: 'it contains a backslash');
        }

        $moduleName = '';
        $templatePath = $template;

        if (str_contains($template, '::')) {
            [$moduleName, $templatePath] = explode('::', $template, 2);

            if (preg_match(self::MODULE_NAME_PATTERN, $moduleName) !== 1) {
                throw InvalidTemplateException::invalidName(
                    templateName: $template,
                    reason: "the module name '$moduleName' is empty or contains characters outside [A-Za-z0-9_.-]",
                );
            }
        }

        $this->validateTemplatePath($template, $templatePath);

        return [$moduleName, $templatePath];
    }

    /**
     * @throws InvalidTemplateException
     */
    private function validateTemplatePath(
        string $template,
        string $templatePath,
    ): void {
        if ($templatePath === '') {
            throw InvalidTemplateException::invalidName(templateName: $template, reason: 'the template path is empty');
        }

        if (str_starts_with($templatePath, '/')) {
            throw InvalidTemplateException::invalidName(
                templateName: $template,
                reason: 'absolute paths are not allowed',
            );
        }

        foreach (explode('/', $templatePath) as $segment) {
            if ($segment === '') {
                throw InvalidTemplateException::invalidName(
                    templateName: $template,
                    reason: 'it contains an empty path segment',
                );
            }

            if (
                $segment === '.'
                || $segment === '..'
            ) {
                throw InvalidTemplateException::invalidName(
                    templateName: $template,
                    reason: "it contains a '$segment' path segment",
                );
            }

            if (preg_match(self::PATH_SEGMENT_PATTERN, $segment) !== 1) {
                throw InvalidTemplateException::invalidName(
                    templateName: $template,
                    reason: "the path segment '$segment' contains characters outside [A-Za-z0-9_.-]",
                );
            }
        }
    }

    /**
     * Guard against symlinks (or any other indirection) escaping the module's views directory.
     *
     * @throws InvalidTemplateException
     */
    private function assertWithinViewsDirectory(
        string $template,
        string $path,
        string $viewsDirectory,
    ): void {
        $realPath = realpath($path);
        $realViewsDirectory = realpath($viewsDirectory);

        if (
            $realPath === false
            || $realViewsDirectory === false
            || !str_starts_with($realPath, rtrim($realViewsDirectory, '/') . '/')
        ) {
            throw InvalidTemplateException::outsideViewsDirectory(
                templateName: $template,
                resolvedPath: $realPath === false ? $path : $realPath,
                viewsDirectory: $viewsDirectory,
            );
        }
    }

    /**
     * Check if a module declares templates_for targeting the given short module name.
     */
    private function matchesTemplatesFor(
        ModuleManifest $module,
        string $shortModuleName,
    ): bool {
        $templatesFor = $module->extra['marko']['templates_for'] ?? null;

        if (!is_string($templatesFor)) {
            return false;
        }

        return $this->matchesModuleName($templatesFor, $shortModuleName);
    }

    /**
     * Check if a full module name matches a short module name.
     * 'vendor/blog' matches 'blog', 'marko/core' matches 'core'
     * Empty shortName matches all modules (template without module prefix)
     */
    private function matchesModuleName(
        string $fullName,
        string $shortName,
    ): bool {
        if ($shortName === '') {
            return true;
        }

        if ($fullName === $shortName) {
            return true;
        }

        $parts = explode('/', $fullName);

        return end($parts) === $shortName;
    }
}
