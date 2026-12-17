<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Marko\Core\Attributes\Preference;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Module\ModuleManifest;
use ReflectionClass;

class PreferenceDiscovery
{
    /**
     * Discover preferences in a module's src directory.
     *
     * Scans PHP files for classes with the #[Preference] attribute and returns
     * structured records ready for registration in PreferenceRegistry.
     *
     * @return array<PreferenceRecord>
     * @throws ModuleException|PreferenceConflictException
     */
    public function discoverInModule(
        ModuleManifest $manifest,
    ): array {
        $srcDir = $manifest->path . '/src';

        if (!is_dir($srcDir)) {
            return [];
        }

        $records = [];
        $parser = new ClassFileParser();

        foreach ($parser->findPhpFiles($srcDir) as $file) {
            $filepath = $file->getPathname();

            // Cheap pre-filter: the short name is in every valid spelling (full class
            // name, later group entry, or the `use` line of an alias); reflection decides.
            if (!str_contains($parser->readSource($filepath), 'Preference')) {
                continue;
            }

            $className = $parser->extractClassName($filepath);
            if ($className === null) {
                continue;
            }

            if (!$parser->loadClass($filepath, $className)) {
                continue;
            }

            $reflector = new ReflectionClass($className);
            $attributes = $reflector->getAttributes(Preference::class);

            if (empty($attributes)) {
                continue;
            }

            $preference = $attributes[0]->newInstance();

            if (interface_exists($preference->replaces)) {
                throw PreferenceConflictException::replacesInterface(
                    replacement: $className,
                    interface: $preference->replaces,
                    module: $manifest->name,
                );
            }

            $records[] = new PreferenceRecord(
                replacement: $className,
                replaces: $preference->replaces,
            );
        }

        return $records;
    }
}
