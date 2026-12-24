<?php

declare(strict_types=1);

namespace Marko\Routing;

use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoverySkip;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Module\ModuleManifest;
use Marko\Routing\Exceptions\RouteException;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

/**
 * Reports a method attribute of the app that cannot be found, on a class that has no route.
 *
 * PHP ignores such an attribute, and a class without a readable route attribute is taken for a
 * service. The router checks the classes that are controllers.
 */
readonly class MethodAttributeChecker
{
    public function __construct(
        private RouteAttributeReader $attributeReader,
        private ClassFileParser $classFileParser,
    ) {}

    /**
     * @param array<ModuleManifest> $modules
     * @param list<class-string> $classes Classes that are not controllers
     * @param list<class-string> $routeAttributes Route attributes the modules declare
     * @throws RouteException|ReflectionException|ModuleException
     */
    public function check(
        array $modules,
        array $classes,
        array $routeAttributes,
    ): void {
        $prefixes = $this->namespacePrefixes($modules);

        foreach ($classes as $className) {
            foreach ($this->codeOf(new ReflectionClass($className)) as $code) {
                foreach ($this->methodsWrittenIn($code) as $method) {
                    foreach ($method->getAttributes() as $attribute) {
                        $this->checkAttribute(
                            $attribute->getName(),
                            $code->getNamespaceName(),
                            $prefixes,
                            $routeAttributes,
                            $className,
                            $method->getName(),
                        );
                    }
                }
            }
        }
    }

    /**
     * @param list<string> $prefixes
     * @param list<class-string> $routeAttributes
     * @throws RouteException|ModuleException
     */
    private function checkAttribute(
        string $name,
        string $namespace,
        array $prefixes,
        array $routeAttributes,
        string $className,
        string $methodName,
    ): void {
        $isOwnNamespace = $this->namespaceOf($name) === $namespace;

        if (
            !$isOwnNamespace
            && !array_any($prefixes, str_starts_with($name, ?))
        ) {
            return;
        }

        if (array_any(DiscoverySkips::all(), fn (DiscoverySkip $skip): bool => $skip->className === $name)) {
            return;
        }

        $error = $this->attributeReader->loadError($name);

        if ($error !== null) {
            $missingClass = (string) MarkoException::extractMissingClass($error);

            if ($this->classFileParser->skipForSuggestedPackage($error->getFile(), $name, $missingClass)) {
                return;
            }

            throw RouteException::methodAttributeParentNotFound(
                class: $className,
                method: $methodName,
                attribute: $name,
                missingClass: $missingClass,
                previous: $error,
            );
        }

        if ($isOwnNamespace) {
            $routeAttribute = array_find(
                $routeAttributes,
                fn (string $candidate): bool => $this->shortNameOf($candidate) === $this->shortNameOf($name),
            );

            if (
                $routeAttribute !== null
                && !class_exists($name)
            ) {
                throw RouteException::routeAttributeUseLineMissing(
                    class: $className,
                    method: $methodName,
                    attribute: $name,
                    routeAttribute: $routeAttribute,
                );
            }

            return;
        }

        if (!class_exists($name)) {
            throw RouteException::methodAttributeClassNotFound(
                class: $className,
                method: $methodName,
                attribute: $name,
            );
        }
    }

    /**
     * The class and every trait it uses, nested ones too. A short name in a trait is looked up in the
     * namespace of the trait.
     *
     * @param ReflectionClass<object> $class
     * @return list<ReflectionClass<object>>
     */
    private function codeOf(
        ReflectionClass $class,
    ): array {
        $code = [$class];

        foreach ($class->getTraits() as $trait) {
            $code = [...$code, ...$this->codeOf($trait)];
        }

        return $code;
    }

    /**
     * The methods a class or trait wrote itself: neither inherited nor taken from a trait.
     *
     * @param ReflectionClass<object> $code
     * @return list<ReflectionMethod>
     */
    private function methodsWrittenIn(
        ReflectionClass $code,
    ): array {
        return array_values(array_filter(
            $code->getMethods(),
            fn (ReflectionMethod $method): bool => $method->class === $code->name
                && $method->getFileName() === $code->getFileName()
                && $method->getStartLine() >= $code->getStartLine()
                && $method->getEndLine() <= $code->getEndLine(),
        ));
    }

    /**
     * The PSR-4 namespaces of the modules, each with its trailing backslash. An empty prefix matches every name.
     *
     * @param array<ModuleManifest> $modules
     * @return list<string>
     */
    private function namespacePrefixes(
        array $modules,
    ): array {
        $prefixes = array_merge(...array_map(
            fn (ModuleManifest $module): array => array_keys($module->autoload),
            $modules,
        ));

        return array_values(array_map(
            fn (string $prefix): string => rtrim($prefix, '\\') . '\\',
            array_filter($prefixes, fn (string $prefix): bool => $prefix !== ''),
        ));
    }

    private function namespaceOf(
        string $name,
    ): string {
        $position = strrpos($name, '\\');

        return $position === false ? '' : substr($name, 0, $position);
    }

    private function shortNameOf(
        string $name,
    ): string {
        return substr($name, strrpos('\\' . $name, '\\'));
    }
}
