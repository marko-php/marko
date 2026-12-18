<?php

declare(strict_types=1);

namespace Marko\Config\Exceptions;

class ConfigSectionException extends ConfigException
{
    /**
     * @param class-string $enum
     * @param array<int, int|string> $allowed
     */
    public static function unknownEnumValue(
        string $key,
        string $enum,
        array $allowed,
    ): self {
        return new self(
            message: "Configuration key \"$key\" is not a case of $enum",
            context: 'Allowed values: ' . implode(', ', $allowed),
            suggestion: "Set \"$key\" to one of the allowed values",
        );
    }

    /**
     * @param array<int, class-string> $chain The classes from the outermost to the one that repeats
     */
    public static function nestedLoop(
        array $chain,
    ): self {
        $path = implode(' -> ', $chain);

        return new self(
            message: "Nested config sections contain themselves: $path",
            context: 'A nested section is built from the keys below its own key, so a class that holds itself would be built without end',
            suggestion: 'Remove the parameter that closes the chain, or read that part of the config with ConfigRepositoryInterface',
        );
    }

    /**
     * @param class-string $class
     */
    public static function missingAttribute(
        string $class,
    ): self {
        return new self(
            message: "$class cannot be built from config: it has no #[ConfigSection] attribute",
            context: 'The hydrator reads the section name from the attribute on the class',
            suggestion: "Add #[ConfigSection('section.name')] to $class",
        );
    }

    /**
     * @param class-string $preference
     * @param class-string $replaced
     */
    public static function inheritedConstructor(
        string $preference,
        string $replaced,
        string $section,
    ): self {
        return new self(
            message: "$preference replaces the config section class $replaced and inherits its constructor, but has no #[ConfigSection] attribute",
            context: 'PHP does not inherit class attributes, so the container cannot build the replacement from config',
            suggestion: "Add #[ConfigSection('$section')] to $preference, or give it a constructor of its own. Code reads the properties of a config section, so a getter the replacement overrides is not called: compute such a value in a constructor of its own",
        );
    }

    /**
     * @param class-string $class
     */
    public static function namelessRoot(
        string $class,
    ): self {
        return new self(
            message: "$class has a #[ConfigSection] without a name and cannot be built on its own",
            context: 'A section without a name is for nested use only: its keys come from the parameter that holds it',
            suggestion: "Give it a name, #[ConfigSection('section.name')], or use it as a parameter of a named section",
        );
    }

    /**
     * @param class-string $class
     * @param class-string $nestedClass
     */
    public static function namedNestedSection(
        string $class,
        string $parameter,
        string $nestedClass,
    ): self {
        return new self(
            message: "\$$parameter of $class is $nestedClass, a config section with a name, and cannot be nested",
            context: 'Its keys would be ambiguous: they could come from its own name or from the key of the parameter',
            suggestion: "Either drop the name from #[ConfigSection] on $nestedClass to use it as a nested section, or inject $nestedClass where it is needed",
        );
    }

    /**
     * @param class-string $class
     * @param string $type What the parameter declares: a type name, 'no type' or 'variadic'
     */
    public static function unreadableType(
        string $class,
        string $parameter,
        string $type,
    ): self {
        return new self(
            message: "\$$parameter of $class is declared as $type, which cannot be read from config",
            context: 'A section parameter is a string, int, float, bool, array, a backed enum, a Duration or a nested section class',
            suggestion: 'Change the type of the parameter. A service is not config: inject it into the class that uses the config object',
        );
    }

    /**
     * @param class-string $class
     * @param string $type The declared type of the parameter
     * @param string $entryType The type given to #[ListOf]
     */
    public static function invalidListOf(
        string $class,
        string $parameter,
        string $type,
        string $entryType,
    ): self {
        return new self(
            message: "#[ListOf('$entryType')] on \$$parameter of $class cannot be read from config",
            context: "The parameter is declared as $type. ListOf belongs on an array parameter, and its entries are strings, ints, floats, bools or a backed enum",
            suggestion: 'Declare the parameter as array and give ListOf string, int, float, bool or a backed enum class, or remove ListOf',
        );
    }

    /**
     * @param class-string $class
     * @param string $type The declared type of the parameter
     */
    public static function unitWithoutDuration(
        string $class,
        string $parameter,
        string $type,
    ): self {
        return new self(
            message: "A duration unit is set on \$$parameter of $class, which is declared as $type, not Duration",
            context: 'The unit of #[ConfigKey] says whether a whole number means seconds or minutes, and only a Duration parameter has one',
            suggestion: 'Declare the parameter as Time\Duration, or remove the unit from #[ConfigKey]',
        );
    }

    /**
     * @param class-string $class
     */
    public static function notInstantiable(
        string $class,
    ): self {
        return new self(
            message: "$class cannot be built from config: it is abstract or has no public constructor",
            context: 'The hydrator calls the public constructor and passes one argument per parameter',
            suggestion: "Give $class a public constructor with the values of the section as parameters, and make it a concrete class",
        );
    }

    public static function keyedList(
        string $key,
    ): self {
        return new self(
            message: "Configuration key \"$key\" must be a list, not an array with keys",
            context: 'Expected an array with the keys 0, 1, 2 ... in order',
            suggestion: 'Return a plain list for this key. array_filter() keeps the old keys and leaves gaps: wrap the result in array_values()',
        );
    }

    public static function scopedKey(
        string $key,
        string $defaultKey,
        string $class,
    ): self {
        return new self(
            message: "Configuration key \"$key\" exists only as \"$defaultKey\", for a scope",
            context: "Required by $class, a config section object holds one value for the whole application",
            suggestion: 'Section objects are not scoped: read this key with ConfigRepositoryInterface, which resolves the scope, or move the value out of the "default" level',
        );
    }
}
