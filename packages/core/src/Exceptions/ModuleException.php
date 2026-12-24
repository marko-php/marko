<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use Composer\InstalledVersions;
use Error;
use Marko\Routing\Middleware\MiddlewareInterface;
use Throwable;

class ModuleException extends MarkoException
{
    public static function invalidManifest(
        string $moduleName,
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Invalid module manifest for '$moduleName': $reason",
            context: "While loading module '$moduleName'",
            suggestion: 'Check your module.php file for proper structure and required keys',
            previous: $previous,
        );
    }

    /**
     * @param array<int, string> $validKeys
     */
    public static function unknownManifestKey(
        string $modulePhpPath,
        string $key,
        array $validKeys,
    ): self {
        $closest = self::closestKey(key: $key, validKeys: $validKeys);
        $fix = $closest === null
            ? 'valid keys are: ' . implode(', ', $validKeys)
            : "did you mean '$closest'? Valid keys are: " . implode(', ', $validKeys);

        if ($key === 'preferences') {
            $fix = "to bind an interface to a class, use 'bindings'; to replace a class, put "
                . '#[Preference(replaces: ...)] on the replacement class. ' . ucfirst($fix);
        }

        return new self(
            message: "Unknown key '$key' in $modulePhpPath; $fix",
            context: "While loading '$modulePhpPath'",
            suggestion: "Remove the key from module.php; $fix",
        );
    }

    /**
     * @param array<int, string> $validKeys
     */
    public static function manifestEntryWithoutKey(
        string $modulePhpPath,
        array $validKeys,
    ): self {
        $fix = 'every entry needs a key; valid keys are: ' . implode(', ', $validKeys);

        return new self(
            message: "Found a value without a key in $modulePhpPath; $fix",
            context: "While loading '$modulePhpPath'",
            suggestion: "Give the value a key in module.php; $fix",
        );
    }

    /**
     * @param array<int, string> $validKeys
     */
    private static function closestKey(
        string $key,
        array $validKeys,
    ): ?string {
        $closest = null;
        $closestDistance = 3;

        foreach ($validKeys as $validKey) {
            $distance = levenshtein($key, $validKey);

            if ($distance < $closestDistance) {
                $closest = $validKey;
                $closestDistance = $distance;
            }
        }

        return $closest;
    }

    public static function unreadablePath(
        string $path,
        string $reason,
        ?Throwable $previous = null,
    ): self {
        return new self(
            message: "Cannot read '$path'",
            context: $reason,
            suggestion: "Check that the PHP user can read '$path'",
            previous: $previous,
        );
    }

    public static function duplicateModuleName(
        string $moduleName,
        string $firstPath,
        string $secondPath,
    ): self {
        return new self(
            message: "Two enabled modules are named '$moduleName': $firstPath and $secondPath",
            context: 'While resolving the module load order',
            suggestion: "Give one of them another 'name' in its composer.json, remove it, or disable it with "
                . "'enabled' => false in its module.php",
        );
    }

    public static function invalidComposerJson(
        string $composerPath,
        string $reason,
    ): self {
        return new self(
            message: "Invalid JSON in $composerPath: $reason. Fix the file so the module can be loaded",
            context: "While discovering the module that owns '$composerPath'",
            suggestion: 'Check the JSON syntax of composer.json; a namespace backslash must be doubled, '
                . 'for example "App\\\\Blog\\\\"',
        );
    }

    public static function unregisteredAppFolder(
        string $folderPath,
    ): self {
        return new self(
            message: "The folder $folderPath is not registered as a module. "
                . 'Add "extra": {"marko": {"module": true}} to its composer.json',
            context: "While discovering modules in '$folderPath'",
            suggestion: 'To register the folder as a module, add this to its composer.json: '
                . '"extra": {"marko": {"module": true}}. If it is not a module, move the folder out of app/, '
                . 'or give it a composer.json with "extra": {"marko": {"module": false}}',
        );
    }

    public static function missingDependency(
        string $moduleName,
        string $dependencyName,
    ): self {
        return new self(
            message: "Module '$moduleName' requires '$dependencyName' which is not installed",
            context: "While resolving dependencies for '$moduleName'",
            suggestion: "Install the missing package with: composer require $dependencyName",
        );
    }

    public static function missingClassInFile(
        string $filePath,
        string $className,
        string $missingClass,
        Throwable $previous,
    ): self {
        return new self(
            message: "Class '$className' cannot be loaded: it needs '$missingClass', which does not exist",
            context: "While loading $filePath",
            suggestion: self::missingClassSuggestion(
                missingClass: $missingClass,
                alternative: "If the integration is optional, list the package under \"suggest\" in the module's composer.json.",
            ),
            previous: $previous,
        );
    }

    public static function missingAttributeClass(
        string $attributeClass,
        string $subject,
        string $filePath,
    ): self {
        return new self(
            message: "Attribute class '$attributeClass' on $subject does not exist",
            context: "While loading $filePath",
            suggestion: self::missingClassSuggestion(
                missingClass: $attributeClass,
                alternative: 'Remove the attribute if it is not wanted.',
            ),
        );
    }

    public static function missingAttributeParent(
        string $attributeClass,
        string $subject,
        string $filePath,
        Error $previous,
    ): self {
        $missingClass = (string) self::extractMissingClass($previous);

        return new self(
            message: "Attribute class '$attributeClass' on $subject cannot be loaded: it needs '$missingClass', which does not exist",
            context: "While loading $filePath",
            suggestion: self::missingClassSuggestion(
                missingClass: $missingClass,
                alternative: 'Remove the attribute if it is not wanted.',
            ),
            previous: $previous,
        );
    }

    public static function missingAttributeUseLine(
        string $attributeClass,
        string $subject,
        string $filePath,
        string $markoAttributeClass,
    ): self {
        return new self(
            message: "Attribute class '$attributeClass' on $subject does not exist",
            context: "While loading $filePath",
            suggestion: 'The use line is missing: a short name is looked up in the namespace of the class. '
                . "Add: use $markoAttributeClass;",
        );
    }

    /**
     * What to do about a missing class: fix the name when its Marko base package is installed,
     * otherwise install the package. $alternative is the last resort for the not-installed case.
     */
    public static function missingClassSuggestion(
        string $missingClass,
        string $alternative,
    ): string {
        $package = self::inferBasePackageName($missingClass);

        if ($package === null) {
            return "Fix the class name or the use line, or install the package that provides it. $alternative";
        }

        if (InstalledVersions::isInstalled($package)) {
            return "The package $package is installed, so the class name is probably wrong: fix it. "
                . 'If the class belongs to a driver package, install that package instead.';
        }

        return "Install the package with: composer require $package"
            . ' (a package in require-dev is not there after composer install --no-dev). '
            . "If the class name is wrong, fix it. $alternative";
    }

    public static function invalidMiddlewareClass(
        string $moduleName,
        string $className,
        string $reason,
    ): self {
        return new self(
            message: "Invalid globalMiddleware entry in module '$moduleName': $reason",
            context: "While resolving global middleware for '$moduleName'",
            suggestion: "Ensure '$className' exists and implements " . MiddlewareInterface::class,
        );
    }

    public static function invalidMiddlewareEntry(
        string $moduleName,
        string $reason,
    ): self {
        return new self(
            message: "Invalid globalMiddleware entry in module '$moduleName': $reason",
            context: "While resolving global middleware for '$moduleName'",
            suggestion: "Each entry must be a class-string or ['class' => SomeMiddleware::class, 'priority' => 10]",
        );
    }
}
