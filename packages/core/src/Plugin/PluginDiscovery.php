<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Error;
use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Attributes\Subject;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Module\ModuleManifest;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;

class PluginDiscovery
{
    /** A PHP method name, as the language reference defines it */
    private const string METHOD_NAME_PATTERN = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D';

    /**
     * Discover plugin definitions in a module's src directory.
     *
     * Scans PHP files for classes with the #[Plugin] attribute and returns
     * fully parsed PluginDefinition instances ready for registration.
     *
     * @return array<PluginDefinition>
     * @throws Error|ModuleException|PluginException|ReflectionException
     */
    public function discoverInModule(
        ModuleManifest $manifest,
    ): array {
        $srcDir = $manifest->path . '/src';

        if (!is_dir($srcDir)) {
            return [];
        }

        $definitions = [];
        $parser = new ClassFileParser();

        foreach ($parser->findPhpFilesWithAttributes($srcDir) as $file) {
            $filepath = $file->getPathname();

            // Cheap pre-filter: the short name is in every valid spelling (full class
            // name, later group entry, or the `use` line of an alias); reflection decides.
            if (!str_contains($parser->readSource($filepath), 'Plugin')) {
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
            $pluginAttributes = $reflector->getAttributes(Plugin::class);

            if (empty($pluginAttributes)) {
                continue;
            }

            $definitions[] = $this->parsePluginClass($className);
        }

        return $definitions;
    }

    /**
     * Parse a plugin class and extract its definition.
     *
     * @param class-string $pluginClass
     * @throws PluginException|ReflectionException
     */
    public function parsePluginClass(
        string $pluginClass,
    ): PluginDefinition {
        $reflection = new ReflectionClass($pluginClass);
        $pluginAttributes = $reflection->getAttributes(Plugin::class);

        if (empty($pluginAttributes)) {
            throw PluginException::missingPluginAttribute($pluginClass);
        }

        // A name written with a leading backslash is the same class, but never matches a lookup
        $targetClass = ltrim($pluginAttributes[0]->newInstance()->target, '\\');

        $this->assertTargetWrittenAsDeclared($pluginClass, $targetClass);

        // Named in the errors of an attribute. Never false: a plugin is a class of a file
        $pluginFile = (string) $reflection->getFileName();

        $beforeMethods = [];
        $afterMethods = [];
        /** @var array<string, list<string>> $beforeTargets */
        $beforeTargets = [];
        /** @var array<string, list<string>> $afterTargets */
        $afterTargets = [];

        foreach ($reflection->getMethods() as $method) {
            $pluginMethodName = $method->getName();

            $this->validateSubjectParameters($pluginClass, $method, $targetClass);

            $beforeAttributes = $method->getAttributes(Before::class);
            if (!empty($beforeAttributes)) {
                $targetMethodName = $this->targetMethodName(
                    $beforeAttributes[0],
                    $pluginClass,
                    $pluginFile,
                    $pluginMethodName,
                );
                $beforeTargets[$targetMethodName][] = $pluginMethodName;
                $beforeMethods[$targetMethodName] = [
                    'pluginMethod' => $pluginMethodName,
                    'subject' => $this->takesSubject($method),
                ];
            }

            $afterAttributes = $method->getAttributes(After::class);
            if (!empty($afterAttributes)) {
                $targetMethodName = $this->targetMethodName(
                    $afterAttributes[0],
                    $pluginClass,
                    $pluginFile,
                    $pluginMethodName,
                );
                $afterTargets[$targetMethodName][] = $pluginMethodName;
                $afterMethods[$targetMethodName] = [
                    'pluginMethod' => $pluginMethodName,
                    'subject' => $this->takesSubject($method),
                ];
            }
        }

        foreach ($beforeTargets as $targetMethodName => $pluginMethods) {
            if (count($pluginMethods) > 1) {
                throw PluginException::duplicatePluginHook(
                    pluginClass: $pluginClass,
                    timing: 'before',
                    targetMethod: $targetMethodName,
                    methodNames: $pluginMethods,
                );
            }
        }

        foreach ($afterTargets as $targetMethodName => $pluginMethods) {
            if (count($pluginMethods) > 1) {
                throw PluginException::duplicatePluginHook(
                    pluginClass: $pluginClass,
                    timing: 'after',
                    targetMethod: $targetMethodName,
                    methodNames: $pluginMethods,
                );
            }
        }

        return new PluginDefinition(
            $pluginClass,
            $targetClass,
            $beforeMethods,
            $afterMethods,
        );
    }

    /**
     * PHP finds a class by any casing of its name, but plugins are looked up by the declared one, so a target
     * written differently would never run. A target that does not exist is left to registration.
     *
     * @throws PluginException|ReflectionException
     */
    private function assertTargetWrittenAsDeclared(
        string $pluginClass,
        string $targetClass,
    ): void {
        if (!$this->targetExists($targetClass)) {
            return;
        }

        $declaredName = new ReflectionClass($targetClass)->getName();

        if ($declaredName !== $targetClass) {
            throw PluginException::targetNameMismatch(
                pluginClass: $pluginClass,
                writtenName: $targetClass,
                declaredName: $declaredName,
            );
        }
    }

    /**
     * The target method a #[Before] or #[After] attribute names; without one, the plugin method's own name.
     *
     * @param ReflectionAttribute<Before>|ReflectionAttribute<After> $attribute
     * @throws PluginException|ReflectionException when the arguments in the plugin file do not fit the attribute,
     *         or `method` is not a method name
     */
    private function targetMethodName(
        ReflectionAttribute $attribute,
        string $pluginClass,
        string $pluginFile,
        string $pluginMethod,
    ): string {
        $attributeName = new ReflectionClass($attribute->getName())->getShortName();

        try {
            $targetMethod = $attribute->newInstance()->method ?? $pluginMethod;
        } catch (Error $error) {
            throw PluginException::invalidAttributeArgument(
                pluginClass: $pluginClass,
                pluginFile: $pluginFile,
                method: $pluginMethod,
                attribute: $attributeName,
                error: $error,
            );
        }

        // Without strict_types, PHP turns a leftover #[Before(10)] into the method '10' and says nothing
        if (preg_match(self::METHOD_NAME_PATTERN, $targetMethod) !== 1) {
            throw PluginException::invalidTargetMethodName(
                pluginClass: $pluginClass,
                pluginFile: $pluginFile,
                method: $pluginMethod,
                attribute: $attributeName,
                targetMethod: $targetMethod,
            );
        }

        return $targetMethod;
    }

    /**
     * Validate that a class with #[Before]/#[After] methods also has #[Plugin] attribute.
     *
     * @param class-string $className
     * @throws PluginException|ReflectionException
     */
    public function validatePluginMethods(
        string $className,
    ): void {
        $reflection = new ReflectionClass($className);
        $hasPluginAttribute = !empty($reflection->getAttributes(Plugin::class));

        if ($hasPluginAttribute) {
            return;
        }

        $orphanedMethods = [];
        foreach ($reflection->getMethods() as $method) {
            $hasBeforeAttribute = !empty($method->getAttributes(Before::class));
            $hasAfterAttribute = !empty($method->getAttributes(After::class));

            if (
                $hasBeforeAttribute
                || $hasAfterAttribute
            ) {
                $orphanedMethods[] = $method->getName();
            }
        }

        if (!empty($orphanedMethods)) {
            throw PluginException::orphanedPluginMethods(className: $className, methodNames: $orphanedMethods);
        }
    }

    /**
     * @param class-string $pluginClass
     * @throws PluginException
     */
    private function validateSubjectParameters(
        string $pluginClass,
        ReflectionMethod $method,
        string $targetClass,
    ): void {
        $isHook = !empty($method->getAttributes(Before::class))
            || !empty($method->getAttributes(After::class));

        foreach ($method->getParameters() as $parameter) {
            if (empty($parameter->getAttributes(Subject::class))) {
                continue;
            }

            if (!$isHook) {
                throw PluginException::subjectOnNonHookMethod(
                    pluginClass: $pluginClass,
                    method: $method->getName(),
                    parameter: $parameter->getName(),
                    position: $parameter->getPosition(),
                );
            }

            if ($parameter->getPosition() > 0) {
                throw PluginException::subjectNotFirstParameter(
                    pluginClass: $pluginClass,
                    method: $method->getName(),
                    parameter: $parameter->getName(),
                    position: $parameter->getPosition(),
                );
            }

            if (
                $parameter->isVariadic()
                || $parameter->isPassedByReference()
            ) {
                throw PluginException::subjectNotPlainParameter(
                    pluginClass: $pluginClass,
                    method: $method->getName(),
                    parameter: $parameter->getName(),
                    position: $parameter->getPosition(),
                );
            }

            $this->validateSubjectType($pluginClass, $method, $parameter, $targetClass);
        }
    }

    /**
     * @param class-string $pluginClass
     * @throws PluginException
     */
    private function validateSubjectType(
        string $pluginClass,
        ReflectionMethod $method,
        ReflectionParameter $parameter,
        string $targetClass,
    ): void {
        $type = $parameter->getType();

        if (
            $type === null
            || !$this->targetExists($targetClass)
        ) {
            return;
        }

        if ($this->typeCanHoldTarget($type, $pluginClass, $targetClass)) {
            return;
        }

        throw PluginException::subjectTypeMismatch(
            pluginClass: $pluginClass,
            method: $method->getName(),
            parameter: $parameter->getName(),
            declaredType: (string) $type,
            targetClass: $targetClass,
        );
    }

    private function targetExists(
        string $targetClass,
    ): bool {
        return class_exists($targetClass)
            || interface_exists($targetClass);
    }

    private function typeCanHoldTarget(
        ReflectionType $type,
        string $pluginClass,
        string $targetClass,
    ): bool {
        if ($type instanceof ReflectionUnionType) {
            return array_any(
                $type->getTypes(),
                $this->typeCanHoldTarget(?, $pluginClass, $targetClass),
            );
        }

        if ($type instanceof ReflectionIntersectionType) {
            return array_all(
                $type->getTypes(),
                $this->typeCanHoldTarget(?, $pluginClass, $targetClass),
            );
        }

        if (
            $type instanceof ReflectionNamedType
            && $type->isBuiltin()
        ) {
            return in_array($type->getName(), ['object', 'mixed'], true);
        }

        return $type instanceof ReflectionNamedType
            && is_a($targetClass, $this->resolveTypeName($type->getName(), $pluginClass), true);
    }

    private function resolveTypeName(
        string $typeName,
        string $pluginClass,
    ): string {
        return match ($typeName) {
            'self' => $pluginClass,
            'parent' => get_parent_class($pluginClass) ?: $typeName,
            default => $typeName,
        };
    }

    private function takesSubject(
        ReflectionMethod $method,
    ): bool {
        $firstParameter = $method->getParameters()[0] ?? null;

        return $firstParameter !== null
            && !empty($firstParameter->getAttributes(Subject::class));
    }
}
