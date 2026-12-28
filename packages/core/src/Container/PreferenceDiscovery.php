<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Error;
use Marko\Core\Attributes\Preference;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoverySkip;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\MarkoException;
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
     * @throws Error|ModuleException|PreferenceConflictException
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

        foreach ($parser->findPhpFilesWithAttributes($srcDir) as $file) {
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

            // A name written with a leading backslash is the same class, but never matches a lookup
            $replaces = ltrim($attributes[0]->newInstance()->replaces, '\\');

            if (!$this->replacesAKnownClass($parser, $manifest, $filepath, $className, $replaces)) {
                continue;
            }

            $records[] = new PreferenceRecord(
                $className,
                $replaces,
            );
        }

        return $records;
    }

    /**
     * Check that a Preference replaces a class that exists.
     *
     * @return bool False when the Preference is left out because the replaced class is skipped
     * @throws Error|ModuleException|PreferenceConflictException
     */
    private function replacesAKnownClass(
        ClassFileParser $parser,
        ModuleManifest $manifest,
        string $filepath,
        string $className,
        string $replaces,
    ): bool {
        try {
            $isInterface = interface_exists($replaces);
            $exists = $isInterface
                || class_exists($replaces);
        } catch (Error $error) {
            $missingClass = MarkoException::extractMissingClass($error);

            if (
                $missingClass === null
                || MarkoException::inferBasePackageName($missingClass) === null
            ) {
                throw $error;
            }

            if (!$parser->skipForSuggestedPackage($error->getFile(), $replaces, $missingClass)) {
                throw ModuleException::missingClassInFile(
                    filePath: $error->getFile(),
                    className: $replaces,
                    missingClass: $missingClass,
                    previous: $error,
                );
            }

            $isInterface = false;
            $exists = false;
        }

        if ($isInterface) {
            throw PreferenceConflictException::replacesInterface(
                replacement: $className,
                interface: $replaces,
                module: $manifest->name,
            );
        }

        if ($exists) {
            return true;
        }

        $skipped = array_find(
            DiscoverySkips::all(),
            fn (DiscoverySkip $skip): bool => $skip->className === $replaces,
        );

        if ($skipped !== null) {
            DiscoverySkips::record(
                new DiscoverySkip($filepath, $className, $skipped->missingClass, $skipped->missingPackage),
            );

            return false;
        }

        if ($parser->skipForSuggestedPackage($filepath, $className, $replaces)) {
            return false;
        }

        throw PreferenceConflictException::replacesMissingClass(
            replacement: $className,
            missingClass: $replaces,
            module: $manifest->name,
        );
    }
}
