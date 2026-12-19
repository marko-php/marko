<?php

declare(strict_types=1);

namespace Marko\Core\Exceptions;

class PluginException extends MarkoException
{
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

    public static function missingPluginAttribute(
        string $className,
    ): self {
        return new self(
            message: "Class '$className' is not a valid plugin: missing #[Plugin] attribute",
            context: "While parsing plugin class '$className'",
            suggestion: 'Add the #[Plugin(target: TargetClass::class)] attribute to declare the class as a plugin',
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

    /**
     * @param array<string> $interfaces
     */
    public static function ambiguousInterfacePlugins(
        string $concreteClass,
        array $interfaces,
    ): self {
        $interfaceList = implode(', ', $interfaces);

        return new self(
            message: "Cannot determine which interface to intercept for '$concreteClass': multiple interfaces have plugins registered ($interfaceList)",
            context: "While resolving plugin interceptor for '$concreteClass'",
            suggestion: "Put all the plugins on one of these interfaces, the one that declares the methods they hook. Or target the class with #[Plugin(target: $concreteClass::class)]: that works for a class binding and for a closure binding that returns it, as long as the class is not final",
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
            suggestion: self::byReferenceSuggestion($targetClass, $method),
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
            suggestion: self::byReferenceSuggestion($targetClass, $method),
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

    public static function conflictingSortOrder(
        string $targetClass,
        string $targetMethod,
        string $timing,
        string $pluginClass1,
        string $pluginClass2,
        int $sortOrder,
    ): self {
        return new self(
            message: "Two plugins have conflicting sort order ($sortOrder) for $timing hook on '$targetClass::$targetMethod()': $pluginClass1 and $pluginClass2",
            context: "While registering plugin '$pluginClass2' for '$targetClass'",
            suggestion: 'Change the sortOrder on one of the plugins to make execution order deterministic.',
        );
    }
}
