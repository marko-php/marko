<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

use Attribute;
use Composer\Autoload\ClassLoader;
use Error;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\ModuleException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Reports a Marko attribute whose class does not exist.
 *
 * PHP ignores such an attribute without a word. Only names are looked up: no attribute
 * is instantiated and no argument is evaluated.
 */
class AttributeClassChecker
{
    /**
     * Classes that passed. Static, because several parsers run in one process.
     *
     * @var array<string, true>
     */
    private static array $passed = [];

    /** @var array<string, ?string> Marko attribute class, or null when there is none, keyed by short name */
    private static array $markoAttributes = [];

    /**
     * Check the attributes the class declares itself. Each trait it uses is checked as a class of its
     * own, because a short name in a trait is looked up in the namespace of the trait.
     *
     * @param class-string $className
     * @throws Error|ModuleException
     */
    public function check(
        string $className,
    ): void {
        if (isset(self::$passed[$className])) {
            return;
        }

        $class = new ReflectionClass($className);
        $this->checkAttributes($class->getAttributes(), "class $className", $class);

        foreach ($class->getMethods() as $method) {
            if ($this->isDeclaredBy($method, $class)) {
                $this->checkMethod($method, $class);
            }
        }

        foreach ($class->getProperties() as $property) {
            if ($this->isDeclaredBy($property, $class)) {
                $this->checkAttributes(
                    $property->getAttributes(),
                    "property $className::\${$property->getName()}",
                    $class,
                );
            }
        }

        foreach ($class->getTraitNames() as $traitName) {
            $this->check($traitName);
        }

        self::$passed[$className] = true;
    }

    /**
     * @param ReflectionClass<object> $class
     * @throws Error|ModuleException
     */
    private function checkMethod(
        ReflectionMethod $method,
        ReflectionClass $class,
    ): void {
        $name = "$class->name::{$method->getName()}()";
        $this->checkAttributes($method->getAttributes(), "method $name", $class);

        foreach ($method->getParameters() as $parameter) {
            $this->checkAttributes(
                $parameter->getAttributes(),
                "parameter \${$parameter->getName()} of $name",
                $class,
            );
        }
    }

    /**
     * Whether the class wrote the member itself: it is neither inherited nor taken from a trait.
     *
     * @param ReflectionClass<object> $class
     */
    private function isDeclaredBy(
        ReflectionMethod|ReflectionProperty $member,
        ReflectionClass $class,
    ): bool {
        if ($member->class !== $class->name) {
            return false;
        }

        if ($member instanceof ReflectionMethod) {
            return $member->getFileName() === $class->getFileName()
                && $member->getStartLine() >= $class->getStartLine()
                && $member->getEndLine() <= $class->getEndLine();
        }

        return !$member->isPromoted()
            && !$this->traitDeclaresProperty($class, $member->getName());
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function traitDeclaresProperty(
        ReflectionClass $class,
        string $property,
    ): bool {
        return array_any(
            $class->getTraits(),
            fn (ReflectionClass $trait): bool => $trait->hasProperty($property)
                || $this->traitDeclaresProperty($trait, $property),
        );
    }

    /**
     * @param array<ReflectionAttribute<object>> $attributes
     * @param ReflectionClass<object> $class
     * @throws Error|ModuleException
     */
    private function checkAttributes(
        array $attributes,
        string $subject,
        ReflectionClass $class,
    ): void {
        foreach ($attributes as $attribute) {
            $this->checkAttribute($attribute->getName(), $subject, $class);
        }
    }

    /**
     * A name is looked up only when it is a Marko name or written in the namespace of the code that uses
     * it (a forgotten use line), so a broken attribute of another vendor cannot stop the boot.
     *
     * @param ReflectionClass<object> $class
     * @throws Error|ModuleException
     */
    private function checkAttribute(
        string $name,
        string $subject,
        ReflectionClass $class,
    ): void {
        $isMarko = str_starts_with($name, 'Marko\\');
        $isInNamespace = $this->isInNamespaceOf($name, $class);

        if (
            !$isMarko
            && !$isInNamespace
        ) {
            return;
        }

        $file = (string) $class->getFileName();
        $marko = $isInNamespace
            ? $this->markoAttributeNamed(substr($name, (int) strrpos('\\' . $name, '\\')))
            : null;

        // An own attribute is loaded only when a Marko attribute has its name, so that its own file reports
        // its errors: a file that failed once is not required again and would be left out without a word.
        if (
            !$isMarko
            && $marko === null
        ) {
            return;
        }

        try {
            if (class_exists($name)) {
                return;
            }
        } catch (Error $e) {
            if (!$isMarko) {
                throw $e;
            }

            throw MarkoException::extractMissingClass($e) === null
                ? $e
                : ModuleException::missingAttributeParent($name, $subject, $file, $e);
        }

        if ($marko !== null) {
            throw ModuleException::missingAttributeUseLine($name, $subject, $file, $marko);
        }

        throw ModuleException::missingAttributeClass($name, $subject, $file);
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function isInNamespaceOf(
        string $name,
        ReflectionClass $class,
    ): bool {
        $position = strrpos($name, '\\');
        $namespace = $position === false ? '' : substr($name, 0, $position);

        return $namespace === $class->getNamespaceName();
    }

    private function markoAttributeNamed(
        string $shortName,
    ): ?string {
        if (!array_key_exists($shortName, self::$markoAttributes)) {
            self::$markoAttributes[$shortName] = $this->findMarkoAttribute($shortName);
        }

        return self::$markoAttributes[$shortName];
    }

    private function findMarkoAttribute(
        string $shortName,
    ): ?string {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            foreach (array_keys($loader->getPrefixesPsr4()) as $prefix) {
                if (!str_starts_with($prefix, 'Marko\\')) {
                    continue;
                }

                foreach (['Attributes', 'Seed'] as $folder) {
                    $candidate = $prefix . $folder . '\\' . $shortName;

                    if ($this->isAttributeClass($candidate)) {
                        return $candidate;
                    }
                }
            }
        }

        return null;
    }

    private function isAttributeClass(
        string $candidate,
    ): bool {
        try {
            return class_exists($candidate)
                && (new ReflectionClass($candidate))->getAttributes(Attribute::class) !== [];
        } catch (Error) {
            // It exists but cannot be loaded, such as an attribute whose parent is not installed
            return true;
        }
    }
}
