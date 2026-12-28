<?php

declare(strict_types=1);

namespace Marko\Config\Discovery;

use Marko\Config\Attributes\ConfigSection;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use ReflectionClass;

/**
 * Finds the classes with a named #[ConfigSection] in every module's src/ directory.
 *
 * A nameless section is left out: it is checked through the class that nests it.
 */
readonly class ConfigSectionDiscovery
{
    public function __construct(
        private ClassFileParser $classFileParser = new ClassFileParser(),
    ) {}

    /**
     * @param array<ModuleManifest> $modules Enabled modules in load order
     * @return list<class-string>
     *
     * @throws ModuleException
     */
    public function discover(
        array $modules,
    ): array {
        $classes = [];

        foreach ($modules as $module) {
            foreach ($this->classFileParser->findPhpFilesWithAttributes($module->path . '/src') as $file) {
                $filePath = $file->getPathname();

                if (!str_contains($this->classFileParser->readSource($filePath), 'ConfigSection')) {
                    continue;
                }

                foreach ($this->classFileParser->extractClassNames($filePath) as $className) {
                    if (!$this->classFileParser->loadClass($filePath, $className)) {
                        continue;
                    }

                    /** @var class-string $className */
                    if ($this->hasNamedSection($className)) {
                        $classes[] = $className;
                    }
                }
            }
        }

        return $classes;
    }

    /**
     * @param class-string $className
     */
    private function hasNamedSection(
        string $className,
    ): bool {
        $attribute = new ReflectionClass($className)->getAttributes(ConfigSection::class)[0] ?? null;

        return $attribute?->newInstance()->name !== null;
    }
}
