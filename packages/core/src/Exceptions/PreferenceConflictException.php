<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

class PreferenceConflictException extends MarkoException
{
    /**
     * @param string[] $modules
     */
    public static function multiplePreferences(
        string $original,
        array $modules,
    ): self {
        $moduleList = implode(', ', $modules);

        return new self(
            message: "Multiple modules define a Preference for the same class '$original': $moduleList",
            context: "While discovering Preferences for '$original'",
            suggestion: 'Only one module at the same priority level can define a Preference for a class. Move one Preference to a higher-priority module (app/ overrides modules/ overrides vendor/) or remove the duplicate',
        );
    }

    public static function replacesInterface(
        string $replacement,
        string $interface,
        string $module,
    ): self {
        $interface = ltrim($interface, '\\');

        return new self(
            message: "Class '$replacement' in module '$module' has a #[Preference] that replaces the interface '$interface'. Interfaces are bound, not replaced",
            context: "While discovering Preferences in module '$module'",
            suggestion: "Remove the #[Preference] attribute and add 'bindings' => [\\$interface::class => \\$replacement::class] to the module's module.php. To replace the class that another module binds to '$interface', name that class in 'replaces'",
        );
    }

    public static function replacesMissingClass(
        string $replacement,
        string $missingClass,
        string $module,
    ): self {
        return new self(
            message: "Class '$replacement' in module '$module' has a #[Preference] that replaces '$missingClass', but no class with this name exists",
            context: "While discovering Preferences in module '$module'",
            suggestion: ModuleException::missingClassSuggestion(
                missingClass: $missingClass,
                alternative: 'Remove the #[Preference] attribute if it is not wanted.',
            ),
        );
    }

    public static function circularPreference(
        string $original,
        string $cycleTarget,
    ): self {
        return new self(
            message: "Circular preference detected: '$cycleTarget' is part of a cycle starting from '$original'",
            context: "While resolving preference chain for '$original'",
            suggestion: 'Check your #[Preference] attributes for circular references (e.g., A replaces B and B replaces A) and remove the cycle',
        );
    }
}
