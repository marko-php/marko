<?php

declare(strict_types=1);

namespace Marko\CodeIndexer\Views;

use Marko\CodeIndexer\ValueObject\ModuleInfo;
use Marko\CodeIndexer\ValueObject\TemplateEntry;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class TemplateScanner
{
    /** @param list<string> $extensions */
    public function __construct(
        private readonly array $extensions = ['latte', 'twig'],
    ) {}

    /** @return list<TemplateEntry> The templates of the module, sorted by path */
    public function scan(
        ModuleInfo $module,
    ): array {
        $viewsDir = $module->path . '/resources/views';

        if (!is_dir($viewsDir)) {
            return [];
        }

        $entries = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($viewsDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }

            $ext = $file->getExtension();

            if (!in_array($ext, $this->extensions, true)) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($viewsDir) + 1);
            $templateName = preg_replace('/\.' . preg_quote($ext, '/') . '$/', '', $relative);
            $templateName = str_replace(DIRECTORY_SEPARATOR, '/', $templateName);

            $entries[] = new TemplateEntry(
                moduleName: $module->name,
                templateName: $templateName,
                absolutePath: $file->getPathname(),
                extension: $ext,
                templatesFor: $module->templatesFor,
                source: $module->source,
            );
        }

        // The directory order depends on the file system; sort so the index does not.
        usort(
            $entries,
            fn (TemplateEntry $a, TemplateEntry $b): int => strcmp($a->absolutePath, $b->absolutePath),
        );

        return $entries;
    }
}
