<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

use Error;

class PluginException extends MarkoException
{
    /** Ends a suggestion that only the author of the module can follow: whoever reads it may not be that */
    private const string NOT_YOUR_MODULE = 'If this module is not yours, update it to a newer version, or '
        . 'report the problem to its author.';

    public static function invalidConfiguration(
        string $pluginClass,
        string $reason,
    ): self {
        return new self(
            message: "Invalid plugin configuration for '$pluginClass': $reason",
            context: "While registering plugin '$pluginClass'",
            suggestion: 'Ensure your plugin class implements the correct interface and has valid #[Before] or #[After] attributes',
        );
    }

    public static function invalidModuleEntry(
        string $module,
        string $moduleFile,
        string $problem,
        string $line,
    ): self {
        return new self(
            message: "Module '$module' has an invalid plugin entry in module.php: $problem",
            context: "While reading the plugin keys of module '$module' in $moduleFile",
            suggestion: "Write it like this: $line. " . self::NOT_YOUR_MODULE,
        );
    }

    public static function unknownTargetClass(
        string $module,
        string $moduleFile,
        string $targetClass,
    ): self {
        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "'plugins' names the target class '$targetClass', but no class or interface with this name exists",
            line: "'plugins' => [TargetClass::class => [...]], with the full name of an existing class and its exact case. "
                . "Remove the entry if it is not wanted, or list its package under 'suggest' in composer.json "
                . 'if the package is optional',
        );
    }

    public static function unknownTargetMethod(
        string $module,
        string $moduleFile,
        string $targetClass,
        string $method,
    ): self {
        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "'plugins' names '$targetClass::$method()', but the class has no method $method()",
            line: "'plugins' => [\\$targetClass::class => ['method' => [...]]], with the name of a method of "
                . "'$targetClass' and its exact case",
        );
    }

    /**
     * @param string $subject The module.php key the entry is in, with the method it is for
     */
    public static function unknownPluginClass(
        string $module,
        string $moduleFile,
        string $subject,
        string $pluginClass,
        string $line,
    ): self {
        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "$subject names '$pluginClass', but no class with this name exists",
            line: "$line, with the full name of an existing plugin class and its exact case. Remove the entry if it "
                . "is not wanted, or list its package under 'suggest' in composer.json if the package is optional",
        );
    }

    /**
     * @param string $subject The module.php key the entry is in, with the method it is for
     */
    public static function entryIsNotAPlugin(
        string $module,
        string $moduleFile,
        string $subject,
        string $pluginClass,
        string $line,
    ): self {
        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "$subject names '$pluginClass', which is not a plugin: it has no #[Plugin] attribute",
            line: "$line, with the name of a class that has #[Plugin], or remove the entry",
        );
    }

    /**
     * @param string $subject The module.php key the entry is in, with the method it is for
     */
    public static function entryOutsideSource(
        string $module,
        string $moduleFile,
        string $subject,
        string $pluginClass,
        string $file,
        string $line,
    ): self {
        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "$subject names '$pluginClass', which discovery did not find in $file. It reads one class per file "
                . 'in the src/ directory of a module',
            line: "$line, after moving the class into a file of its own in the src/ directory of its module, "
                . 'or remove the entry',
        );
    }

    /**
     * @param string $subject The module.php key the entry is in, with the method it is for
     * @param 'before'|'after'|null $listTiming Set when the plugin acts on the method, but only at the other timing
     * @param list<class-string> $interfaces The interfaces of the target whose plugins the entry could name too
     */
    public static function entryDoesNotAct(
        string $module,
        string $moduleFile,
        string $subject,
        string $pluginClass,
        string $line,
        ?string $listTiming = null,
        ?string $targetClass = null,
        array $interfaces = [],
    ): self {
        $otherTiming = $listTiming === 'before' ? 'after' : 'before';
        $at = $listTiming === null ? '' : " in '$listTiming', only in '$otherTiming'";
        // A list on a class can also name the plugins of its interfaces
        $of = $interfaces === []
            ? 'this target'
            : "'$targetClass' or of an interface it implements ('" . implode("', '", $interfaces) . "')";

        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "$subject names '$pluginClass', which does not act on that method$at",
            line: "$line, with a plugin that has #[Before] or #[After] for this method of $of, or remove the entry",
        );
    }

    /**
     * A switch names the target its plugin is registered under, also when the plugin runs on a class of it.
     *
     * @param string $subject The module.php key the entry is in, with the method it is for
     * @param 'disabled'|'enabled' $key
     */
    public static function switchOfInterfacePlugin(
        string $module,
        string $moduleFile,
        string $subject,
        string $pluginClass,
        string $interface,
        string $method,
        string $key,
    ): self {
        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "$subject names '$pluginClass', which targets the interface '$interface'",
            line: "'plugins' => [\\$interface::class => ['$method' => ['$key' => [\\$pluginClass::class]]]], "
                . 'under the interface, which switches it for every class that implements it',
        );
    }

    /**
     * @param 'before'|'after' $timing
     * @param array<int, string> $modules The module of each tied list
     */
    public static function conflictingLists(
        string $targetClass,
        string $method,
        string $timing,
        array $modules,
    ): self {
        $unique = array_unique($modules);
        $moduleList = implode(', ', $unique);
        $context = "While choosing the '$timing' list of '$targetClass::$method()'";

        if (count($unique) === 1) {
            return new self(
                message: "Module '$moduleList' has two '$timing' lists for '$targetClass::$method()' in module.php",
                context: $context,
                suggestion: "Merge them into one list under '$targetClass'. A class that a Preference replaces and its replacement are the same target, so a list under each is two lists for one method",
            );
        }

        return new self(
            message: "Multiple modules list the '$timing' plugins of '$targetClass::$method()' at the same priority: $moduleList",
            context: $context,
            suggestion: "Write one '$timing' list for this method in a module of a higher tier (vendor, then modules, then app), which replaces them all, or keep only one of these lists",
        );
    }

    /**
     * @param array<int, string> $modules The modules of one tier that disagree, or the one that contradicts itself
     * @param bool $wholePlugin Set when one module contradicts itself about the whole plugin, not one method
     */
    public static function conflictingSwitches(
        string $pluginClass,
        string $targetClass,
        string $method,
        array $modules,
        bool $wholePlugin = false,
    ): self {
        $moduleList = implode(', ', $modules);
        $context = "While deciding whether plugin '$pluginClass' is on for '$targetClass::$method()'";

        if (count($modules) === 1) {
            $remove = $wholePlugin
                ? "from 'disabledPlugins' or from 'enabledPlugins'"
                : "from 'disabled' or from 'enabled' under 'plugins' for this method. A class that a Preference replaces and its replacement are the same target";

            return new self(
                message: "Module '$moduleList' turns plugin '$pluginClass' both on and off for '$targetClass::$method()' in module.php",
                context: $context,
                suggestion: "Remove '$pluginClass' $remove",
            );
        }

        return new self(
            message: "Multiple modules disagree at the same priority on whether plugin '$pluginClass' is on for '$targetClass::$method()': $moduleList",
            context: $context,
            suggestion: "Turn '$pluginClass' on or off in a module of a higher tier (vendor, then modules, then app), which settles it, or remove one of these entries from module.php",
        );
    }

    /**
     * @param string $subject The list, with the method it is for
     */
    public static function listWithoutMarker(
        string $module,
        string $moduleFile,
        string $subject,
        string $line,
    ): self {
        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "the $subject has no OtherPlugins::class marker",
            line: "$line. OtherPlugins::class is where the plugins the list does not name run: put it first, "
                . 'between two plugins, or last',
        );
    }

    /**
     * @param string $subject The list, with the method it is for
     * @param string $entry The marker or plugin class the list names again
     */
    public static function duplicateListEntry(
        string $module,
        string $moduleFile,
        string $subject,
        string $entry,
        string $line,
    ): self {
        return self::invalidModuleEntry(
            module: $module,
            moduleFile: $moduleFile,
            problem: "the $subject names $entry more than once",
            line: "$line, with each entry once, at the place where it should run",
        );
    }

    public static function missingPluginAttribute(
        string $className,
    ): self {
        return new self(
            message: "Class '$className' is not a valid plugin: missing #[Plugin] attribute",
            context: "While parsing plugin class '$className'",
            suggestion: 'Add the #[Plugin(target: TargetClass::class)] attribute to declare the class as a plugin',
        );
    }

    public static function targetNameMismatch(
        string $pluginClass,
        string $writtenName,
        string $declaredName,
    ): self {
        return new self(
            message: "Plugin '$pluginClass' targets '$writtenName', but the name of that class or interface is "
                . "'$declaredName', so the plugin would never run",
            context: "While parsing plugin class '$pluginClass'",
            suggestion: "Write #[Plugin(target: \\$declaredName::class)], with the exact case",
        );
    }

    /**
     * @param array<string> $methodNames
     */
    public static function orphanedPluginMethods(
        string $className,
        array $methodNames,
    ): self {
        $methods = implode(', ', $methodNames);

        return new self(
            message: "Class '$className' has #[Before] or #[After] methods but is not a plugin: $methods",
            context: "While validating plugin methods in '$className'",
            suggestion: 'Add the #[Plugin(target: TargetClass::class)] attribute to the class, or remove the #[Before]/#[After] attributes from the methods',
        );
    }

    /**
     * @param string $attribute The short name of the attribute, 'Before' or 'After'
     */
    public static function invalidAttributeArgument(
        string $pluginClass,
        string $pluginFile,
        string $method,
        string $attribute,
        Error $error,
    ): self {
        return new self(
            message: "Plugin method '$pluginClass::$method()' has an invalid #[$attribute] attribute: {$error->getMessage()}",
            context: "While parsing plugin class '$pluginClass' in $pluginFile",
            suggestion: self::attributeArgumentSuggestion($attribute),
            previous: $error,
        );
    }

    /**
     * @param string $attribute The short name of the attribute, 'Before' or 'After'
     */
    public static function invalidTargetMethodName(
        string $pluginClass,
        string $pluginFile,
        string $method,
        string $attribute,
        string $targetMethod,
    ): self {
        return new self(
            message: "Plugin method '$pluginClass::$method()' has an invalid #[$attribute] attribute: "
                . "'$targetMethod' is not a method name",
            context: "While parsing plugin class '$pluginClass' in $pluginFile",
            suggestion: self::attributeArgumentSuggestion($attribute),
        );
    }

    /**
     * What a #[Before] or #[After] attribute takes, and where the order of plugins is set instead.
     */
    private static function attributeArgumentSuggestion(
        string $attribute,
    ): string {
        return "#[$attribute] accepts only 'method', the name of the target method, as in "
            . "#[$attribute(method: 'save')]. To set the order in which plugins run, add a list under "
            . "'plugins' in module.php. " . self::NOT_YOUR_MODULE;
    }

    /**
     * @param array<string> $methodNames
     */
    public static function duplicatePluginHook(
        string $pluginClass,
        string $timing,
        string $targetMethod,
        array $methodNames,
    ): self {
        $methods = implode(', ', $methodNames);

        return new self(
            message: "Plugin class '$pluginClass' has multiple $timing hooks targeting '$targetMethod': $methods",
            context: "While parsing plugin class '$pluginClass'",
            suggestion: "Each target method can only have one $timing hook per plugin class. Use separate plugin classes for additional hooks.",
        );
    }

    public static function subjectNotFirstParameter(
        string $pluginClass,
        string $method,
        string $parameter,
        int $position,
    ): self {
        return new self(
            message: "Parameter '\$$parameter' at position $position of '$pluginClass::$method()' is marked #[Subject], but #[Subject] is only allowed on the first parameter",
            context: "While parsing plugin class '$pluginClass'",
            suggestion: "Move '\$$parameter' to the first parameter of '$method()'; the target's arguments (and \$result for after plugins) follow it",
        );
    }

    public static function subjectNotPlainParameter(
        string $pluginClass,
        string $method,
        string $parameter,
        int $position,
    ): self {
        return new self(
            message: "Parameter '\$$parameter' at position $position of '$pluginClass::$method()' is marked #[Subject], but #[Subject] cannot be variadic or passed by reference",
            context: "While parsing plugin class '$pluginClass'",
            suggestion: "Declare '\$$parameter' as a plain by-value parameter, for example '#[Subject] TargetClass \$$parameter'",
        );
    }

    public static function subjectOnNonHookMethod(
        string $pluginClass,
        string $method,
        string $parameter,
        int $position,
    ): self {
        return new self(
            message: "Parameter '\$$parameter' at position $position of '$pluginClass::$method()' is marked #[Subject], but '$method()' has neither #[Before] nor #[After], so the subject would never be passed",
            context: "While parsing plugin class '$pluginClass'",
            suggestion: "Add #[Before] or #[After] to '$method()', or remove #[Subject] from '\$$parameter'",
        );
    }

    public static function subjectTypeMismatch(
        string $pluginClass,
        string $method,
        string $parameter,
        string $declaredType,
        string $targetClass,
    ): self {
        return new self(
            message: "Parameter '\$$parameter' of '$pluginClass::$method()' is marked #[Subject] and declared as '$declaredType', which cannot hold the intercepted '$targetClass'",
            context: "While parsing plugin class '$pluginClass'",
            suggestion: "Declare '\$$parameter' as '$targetClass' (or a parent class, an interface it implements, 'object' or 'mixed')",
        );
    }

    public static function cannotTargetPlugin(
        string $pluginClass,
        string $targetClass,
    ): self {
        return new self(
            message: "Plugin '$pluginClass' cannot target '$targetClass' because '$targetClass' is itself a plugin class",
            context: "While registering plugin '$pluginClass' targeting '$targetClass'",
            suggestion: "Plugins cannot modify other plugins. Use a Preference to replace '$targetClass' entirely if you need to change its behavior.",
        );
    }

    public static function replacementNotSubtype(
        string $pluginClass,
        string $targetClass,
        string $replacement,
    ): self {
        return new self(
            message: "Plugin '$pluginClass' targets '$targetClass', but a Preference replaces it with '$replacement', which does not extend or implement '$targetClass', so the plugin's hooks cannot be applied safely",
            context: "While registering plugin '$pluginClass' targeting '$targetClass'",
            suggestion: "Make '$replacement' extend or implement '$targetClass', or move the plugin to '$replacement'",
        );
    }

    public static function cannotInterceptFinal(
        string $targetClass,
    ): self {
        return new self(
            message: "Cannot create interceptor for '$targetClass': final classes cannot be extended",
            context: "While creating plugin interceptor for '$targetClass'",
            suggestion: "Target an interface instead of the final class. Use #[Plugin(target: InterfaceName::class)] where InterfaceName is an interface that '$targetClass' implements, or bind a non-final replacement with a Preference",
        );
    }

    public static function cannotOverrideHookedMethod(
        string $targetClass,
        string $method,
        string $reason,
    ): self {
        return new self(
            message: "Cannot create interceptor for '$targetClass': a plugin hooks '$targetClass::$method()', but the method $reason, so it cannot be overridden",
            context: "While creating plugin interceptor for '$targetClass'",
            suggestion: "Change the declaration of $method() in '$targetClass', or remove the plugin hook on $method()",
        );
    }

    public static function finalClassLosesInterface(
        string $concreteClass,
        string $requestedInterface,
        string $pluggedInterface,
    ): self {
        return new self(
            message: "Cannot give '$concreteClass' to code that asks for '$requestedInterface': the plugin interceptor for '$pluggedInterface' cannot implement '$requestedInterface', and '$concreteClass' is final so it cannot be extended instead",
            context: "While creating plugin interceptor for '$requestedInterface' (plugins on '$pluggedInterface') around '$concreteClass'",
            suggestion: "Remove final from '$concreteClass'. The interceptor can then extend it and is also a '$requestedInterface'",
        );
    }

    public static function cannotInterceptReturnedObject(
        string $concreteClass,
        string $requestedId,
        string $pluginTarget,
    ): self {
        return new self(
            message: "Cannot run the plugins of '$pluginTarget' on the '$concreteClass' that is returned for '$requestedId': the plugin interceptor could not be used where '$requestedId' is asked for, and '$concreteClass' cannot be extended instead",
            context: "While creating plugin interceptor for '$requestedId' (plugins on '$pluginTarget') around '$concreteClass'",
            suggestion: "Make '$concreteClass' a class that can be extended (remove final, and rename any member the interceptor uses itself), or ask for '$pluginTarget' instead of '$requestedId'",
        );
    }

    public static function cannotTargetFinalClass(
        string $pluginClass,
        string $targetClass,
    ): self {
        return new self(
            message: "Plugin '$pluginClass' cannot target '$targetClass' because '$targetClass' is a final class",
            context: "While registering plugin '$pluginClass' targeting '$targetClass'",
            suggestion: "Final classes cannot be extended, so they cannot be intercepted. Use #[Plugin(target: InterfaceName::class)] where InterfaceName is an interface that '$targetClass' implements",
        );
    }

    public static function cannotTargetFinalMethod(
        string $pluginClass,
        string $targetClass,
        string $method,
    ): self {
        return new self(
            message: "Plugin '$pluginClass' cannot hook '$targetClass::$method()' because the method is final",
            context: "While registering plugin '$pluginClass' targeting '$targetClass'",
            suggestion: "Final methods cannot be overridden, so they cannot be intercepted. Use #[Plugin(target: InterfaceName::class)] where InterfaceName is an interface that '$targetClass' implements and that declares $method()",
        );
    }

    /**
     * @param 'Before'|'After' $hook
     */
    public static function hookOnMissingMethod(
        string $pluginClass,
        string $targetClass,
        string $method,
        string $hook,
        string $pluginMethod,
        ?string $closestMethod = null,
        ?string $property = null,
        bool $explicitMethod = false,
    ): self {
        $closest = $closestMethod === null
            ? ''
            : "The closest method of '$targetClass' that can be hooked is $closestMethod(). ";
        $propertyNote = $property === null
            ? ''
            : ": '$targetClass::\$$property' is a property now";

        $suggestion = match (true) {
            $property !== null => $closest . "If $method() was removed or became a property, delete the hook: plugins intercept methods, not properties. To change the class itself, replace it with a Preference. A method that only a subclass or an implementation declares needs that class as the plugin target",
            $closestMethod === null => "If $method() was removed or became a property, delete the hook: plugins intercept methods, not properties. To change the class itself, use a Preference. If only a subclass or an implementation declares $method(), target that class",
            $explicitMethod => "Did you mean $closestMethod()? Correct it to method: '$closestMethod'",
            default => "Did you mean $closestMethod()? Rename the plugin method, or use #[$hook(method: '$closestMethod')]",
        };

        return new self(
            message: "Plugin '$pluginClass' hooks '$targetClass::$method()' with #[$hook] on '$pluginClass::$pluginMethod()', but '$targetClass' has no method $method()$propertyNote",
            context: "While registering plugin '$pluginClass' targeting '$targetClass'",
            suggestion: $suggestion,
        );
    }

    /**
     * @param 'Before'|'After' $hook
     */
    public static function hookOnUnwrappedMethod(
        string $pluginClass,
        string $targetClass,
        string $method,
        string $hook,
        string $pluginMethod,
        string $reason,
    ): self {
        return new self(
            message: "Plugin '$pluginClass' hooks '$targetClass::$method()' with #[$hook] on '$pluginClass::$pluginMethod()', but $method() is $reason, so the interceptor never runs the hook",
            context: "While registering plugin '$pluginClass' targeting '$targetClass'",
            suggestion: "Plugins only intercept public, non-static methods that are not the constructor. Hook a public method of '$targetClass' instead, or replace the class with a Preference",
        );
    }

    public static function cannotHookByReferenceParameter(
        string $pluginClass,
        string $targetClass,
        string $method,
        string $parameter,
    ): self {
        return new self(
            message: "Plugin '$pluginClass' cannot hook '$targetClass::$method()' because its parameter '\$$parameter' is passed by reference",
            context: "While registering plugin '$pluginClass' targeting '$targetClass'",
            suggestion: self::byReferenceSuggestion(targetClass: $targetClass, method: $method),
        );
    }

    public static function cannotHookReturnByReference(
        string $pluginClass,
        string $targetClass,
        string $method,
    ): self {
        return new self(
            message: "Plugin '$pluginClass' cannot hook '$targetClass::$method()' because the method returns by reference",
            context: "While registering plugin '$pluginClass' targeting '$targetClass'",
            suggestion: self::byReferenceSuggestion(targetClass: $targetClass, method: $method),
        );
    }

    private static function byReferenceSuggestion(
        string $targetClass,
        string $method,
    ): string {
        return "Plugins work on values, so the caller's variable would not change. Hook another method of '$targetClass', or replace the class with a Preference instead of hooking $method()";
    }

    public static function unsupportedDefaultValue(
        string $method,
        string $parameter,
        string $objectClass,
    ): self {
        return new self(
            message: "Cannot create interceptor for '$method()': parameter \$$parameter has an object default value ($objectClass) that cannot be reproduced in the generated interceptor",
            context: "While generating plugin interceptor method '$method()'",
            suggestion: "Make the parameter nullable with a null default and create the object in the method body instead, e.g. ?$objectClass \$$parameter = null, then \$$parameter ??= new $objectClass()",
        );
    }

    public static function cannotWrapInterfaceMethod(
        string $interface,
        string $method,
        string $reason,
    ): self {
        return new self(
            message: "Cannot create interceptor for '$interface': its method $method() $reason",
            context: "While generating the plugin interceptor for '$interface'",
            suggestion: "Rename $method() in '$interface', or put the plugins on another interface or class that does not declare it",
        );
    }

    public static function reservedMemberName(
        string $targetClass,
        string $member,
    ): self {
        return new self(
            message: "Cannot create interceptor for '$targetClass': its member '$member' has a name the interceptor uses itself",
            context: "While creating plugin interceptor for '$targetClass'",
            suggestion: "Rename '$member' in '$targetClass', or put the plugins on an interface of '$targetClass' that does not declare it",
        );
    }
}
