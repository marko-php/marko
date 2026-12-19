<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Marko\Core\Attributes\After;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Exceptions\PluginException;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;

class PluginRegistry
{
    /**
     * @var array<class-string, array<PluginDefinition>>
     */
    private array $plugins = [];

    /**
     * Register a plugin definition.
     *
     * @throws PluginException|ReflectionException
     */
    public function register(
        PluginDefinition $plugin,
    ): void {
        $targetClass = $plugin->targetClass;

        $reflection = new ReflectionClass($targetClass);
        if ($reflection->getAttributes(Plugin::class) !== []) {
            throw PluginException::cannotTargetPlugin(
                pluginClass: $plugin->pluginClass,
                targetClass: $targetClass,
            );
        }

        if ($reflection->isFinal()) {
            throw PluginException::cannotTargetFinalClass(
                pluginClass: $plugin->pluginClass,
                targetClass: $targetClass,
            );
        }

        $hookedMethods = array_unique([
            ...array_keys($plugin->beforeMethods),
            ...array_keys($plugin->afterMethods),
        ]);

        foreach ($hookedMethods as $hookedMethod) {
            $isBefore = isset($plugin->beforeMethods[$hookedMethod]);
            $hook = $isBefore ? 'Before' : 'After';
            $pluginMethod = ($isBefore ? $plugin->beforeMethods : $plugin->afterMethods)[$hookedMethod]['pluginMethod'];

            // hasMethod() ignores case, the interceptor does not
            if (
                !$reflection->hasMethod($hookedMethod)
                || $reflection->getMethod($hookedMethod)->getName() !== $hookedMethod
            ) {
                throw PluginException::hookOnMissingMethod(
                    pluginClass: $plugin->pluginClass,
                    targetClass: $targetClass,
                    method: $hookedMethod,
                    hook: $hook,
                    pluginMethod: $pluginMethod,
                    closestMethod: $this->closestHookableMethod($reflection, $hookedMethod),
                    property: $this->publicPropertyBehind($reflection, $hookedMethod),
                    explicitMethod: $this->hasExplicitMethod($plugin->pluginClass, $pluginMethod, $hook),
                );
            }

            $method = $reflection->getMethod($hookedMethod);
            $unwrappedReason = $this->unwrappedReason($method);

            if ($unwrappedReason !== null) {
                throw PluginException::hookOnUnwrappedMethod(
                    pluginClass: $plugin->pluginClass,
                    targetClass: $targetClass,
                    method: $hookedMethod,
                    hook: $hook,
                    pluginMethod: $pluginMethod,
                    reason: $unwrappedReason,
                );
            }

            if ($method->isFinal()) {
                throw PluginException::cannotTargetFinalMethod(
                    pluginClass: $plugin->pluginClass,
                    targetClass: $targetClass,
                    method: $hookedMethod,
                );
            }

            $referenceParameter = array_find(
                $method->getParameters(),
                fn (ReflectionParameter $parameter) => $parameter->isPassedByReference(),
            );

            if ($referenceParameter !== null) {
                throw PluginException::cannotHookByReferenceParameter(
                    pluginClass: $plugin->pluginClass,
                    targetClass: $targetClass,
                    method: $hookedMethod,
                    parameter: $referenceParameter->getName(),
                );
            }

            if ($method->returnsReference()) {
                throw PluginException::cannotHookReturnByReference(
                    pluginClass: $plugin->pluginClass,
                    targetClass: $targetClass,
                    method: $hookedMethod,
                );
            }
        }

        if (!isset($this->plugins[$targetClass])) {
            $this->plugins[$targetClass] = [];
        }

        foreach ($this->plugins[$targetClass] as $existing) {
            foreach ($plugin->beforeMethods as $targetMethod => $entry) {
                foreach ($existing->beforeMethods as $existingTarget => $existingEntry) {
                    if (
                        $existingTarget === $targetMethod
                        && $existingEntry['sortOrder'] === $entry['sortOrder']
                    ) {
                        throw PluginException::conflictingSortOrder(
                            targetClass: $targetClass,
                            targetMethod: $targetMethod,
                            timing: 'before',
                            pluginClass1: $existing->pluginClass,
                            pluginClass2: $plugin->pluginClass,
                            sortOrder: $entry['sortOrder'],
                        );
                    }
                }
            }

            foreach ($plugin->afterMethods as $targetMethod => $entry) {
                foreach ($existing->afterMethods as $existingTarget => $existingEntry) {
                    if (
                        $existingTarget === $targetMethod
                        && $existingEntry['sortOrder'] === $entry['sortOrder']
                    ) {
                        throw PluginException::conflictingSortOrder(
                            targetClass: $targetClass,
                            targetMethod: $targetMethod,
                            timing: 'after',
                            pluginClass1: $existing->pluginClass,
                            pluginClass2: $plugin->pluginClass,
                            sortOrder: $entry['sortOrder'],
                        );
                    }
                }
            }
        }

        $this->plugins[$targetClass][] = $plugin;
    }

    /**
     * Check if any plugins are registered for a given target class.
     *
     * @param class-string $targetClass
     */
    public function hasPluginsFor(
        string $targetClass,
    ): bool {
        return isset($this->plugins[$targetClass])
            && count($this->plugins[$targetClass]) > 0;
    }

    /**
     * Get all plugins for a given target class.
     *
     * @param class-string $targetClass
     * @return array<PluginDefinition>
     */
    public function getPluginsFor(
        string $targetClass,
    ): array {
        return $this->plugins[$targetClass] ?? [];
    }

    /**
     * Get sorted before methods for a specific target method.
     *
     * @param class-string $targetClass
     * @return array<array{pluginClass: class-string, method: string, sortOrder: int, subject: bool}>
     */
    public function getBeforeMethodsFor(
        string $targetClass,
        string $targetMethod,
    ): array {
        return $this->getSortedMethodsFor($targetClass, $targetMethod, 'before');
    }

    /**
     * Get sorted after methods for a specific target method.
     *
     * @param class-string $targetClass
     * @return array<array{pluginClass: class-string, method: string, sortOrder: int, subject: bool}>
     */
    public function getAfterMethodsFor(
        string $targetClass,
        string $targetMethod,
    ): array {
        return $this->getSortedMethodsFor($targetClass, $targetMethod, 'after');
    }

    /**
     * Check if any plugins are registered for the given class or any of its implemented interfaces.
     *
     * @param class-string $class
     * @throws PluginException
     */
    public function hasPluginsForClassOrInterfaces(
        string $class,
    ): bool {
        return $this->getEffectiveTargetClass($class) !== null;
    }

    /**
     * Returns the registry key (class or interface) that has plugins for the given class.
     * Returns null if no plugins are found for the class or any of its interfaces.
     * Throws PluginException if multiple interfaces of the class have plugins registered.
     *
     * @param class-string $class
     * @throws PluginException
     */
    public function getEffectiveTargetClass(
        string $class,
    ): ?string {
        if ($this->hasPluginsFor($class)) {
            return $class;
        }

        $matchingInterfaces = $this->getPluggedInterfaces($class);

        if (count($matchingInterfaces) > 1) {
            throw PluginException::ambiguousInterfacePlugins($class, $matchingInterfaces);
        }

        if (count($matchingInterfaces) === 1) {
            return $matchingInterfaces[0];
        }

        return null;
    }

    /**
     * The interfaces of a class that have plugins registered, sorted by name.
     *
     * @param class-string $class
     * @return array<class-string>
     */
    public function getPluggedInterfaces(
        string $class,
    ): array {
        // A closure binding can be put under a name that is no class or interface, such as 'prices'
        if (
            !class_exists($class)
            && !interface_exists($class)
        ) {
            return [];
        }

        $pluggedInterfaces = array_values(array_filter(
            class_implements($class) ?: [],
            $this->hasPluginsFor(?),
        ));
        sort($pluggedInterfaces);

        return $pluggedInterfaces;
    }

    /**
     * Why the interceptor never wraps a method, or null when it does. It wraps public methods that
     * are neither static nor the constructor.
     */
    private function unwrappedReason(
        ReflectionMethod $method,
    ): ?string {
        return match (true) {
            $method->isConstructor() => 'the constructor',
            $method->isStatic() => 'static',
            $method->isPrivate() => 'private',
            $method->isProtected() => 'protected',
            default => null,
        };
    }

    /**
     * Whether the #[Before] or #[After] attribute of the plugin method sets `method:` itself, also
     * when it equals the plugin method's own name.
     *
     * @param class-string $pluginClass
     * @param 'Before'|'After' $hook
     *
     * @throws ReflectionException
     */
    private function hasExplicitMethod(
        string $pluginClass,
        string $pluginMethod,
        string $hook,
    ): bool {
        $attributeClass = $hook === 'Before' ? Before::class : After::class;
        $attribute = new ReflectionMethod($pluginClass, $pluginMethod)->getAttributes($attributeClass)[0] ?? null;

        return $attribute?->newInstance()->method !== null;
    }

    /**
     * The public property that a hooked name stands for, as it is or with a get/is prefix: both
     * getMaxAge and maxAge stand for $maxAge.
     *
     * @param ReflectionClass<object> $reflection
     *
     * @throws ReflectionException
     */
    private function publicPropertyBehind(
        ReflectionClass $reflection,
        string $method,
    ): ?string {
        $names = [$method];

        if (preg_match('/^(?:get|is)([A-Z].*)$/', $method, $matches) === 1) {
            $names[] = lcfirst($matches[1]);
        }

        return array_find(
            $names,
            fn (string $name): bool => $reflection->hasProperty($name)
                && $reflection->getProperty($name)->isPublic(),
        );
    }

    /**
     * The public, non-static, non-final method of the class whose name is nearest to the given one.
     * Equally near methods are ordered by name.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function closestHookableMethod(
        ReflectionClass $reflection,
        string $method,
    ): ?string {
        $names = array_map(
            fn (ReflectionMethod $candidate): string => $candidate->getName(),
            array_filter(
                $reflection->getMethods(ReflectionMethod::IS_PUBLIC),
                fn (ReflectionMethod $candidate): bool => !$candidate->isStatic()
                    && !$candidate->isConstructor()
                    && !$candidate->isFinal(),
            ),
        );

        $ranks = [];

        foreach ($names as $name) {
            $rank = $this->similarityRank($name, $method);

            if ($rank !== null) {
                $ranks[$name] = $rank;
            }
        }

        uksort(
            $ranks,
            fn (string $a, string $b): int => [$ranks[$a], $a] <=> [$ranks[$b], $b],
        );

        return array_key_first($ranks);
    }

    /**
     * How near a method name is to the hooked name, lower is nearer; null when the names are not similar.
     * A hooked name that is the method behind a leftover before or after prefix (beforeSave for save) ranks
     * first. Otherwise the names must differ by at most two edits, ignoring case, with at least three letters
     * of the longer name unchanged: indx and index are similar, get and set are not.
     */
    private function similarityRank(
        string $name,
        string $hooked,
    ): ?int {
        if (
            preg_match('/^(?:before|after)([A-Z].*)$/', $hooked, $matches) === 1
            && strcasecmp(lcfirst($matches[1]), $name) === 0
        ) {
            return -1;
        }

        $accessorPrefix = $this->accessorPrefix($hooked);

        if (
            $accessorPrefix !== null
            && $this->accessorPrefix($name) !== null
            && $this->accessorPrefix($name) !== $accessorPrefix
        ) {
            return null;
        }

        $longest = max(strlen($name), strlen($hooked));

        if (levenshtein(strtolower($name), strtolower($hooked)) > max(0, min(2, $longest - 3))) {
            return null;
        }

        return levenshtein($name, $hooked);
    }

    /**
     * The accessor prefix (get, set, is, has, can) of a name, when an uppercase letter follows it.
     */
    private function accessorPrefix(
        string $name,
    ): ?string {
        return preg_match('/^(get|set|is|has|can)[A-Z]/', $name, $matches) === 1
            ? $matches[1]
            : null;
    }

    /**
     * Get sorted plugin methods for a specific target method.
     *
     * @param 'before'|'after' $type
     * @return array<array{pluginClass: class-string, method: string, sortOrder: int, subject: bool}>
     */
    private function getSortedMethodsFor(
        string $targetClass,
        string $targetMethod,
        string $type,
    ): array {
        $plugins = $this->getPluginsFor($targetClass);
        $methods = [];

        $methodsProperty = $type === 'before' ? 'beforeMethods' : 'afterMethods';

        foreach ($plugins as $plugin) {
            foreach ($plugin->$methodsProperty as $targetMethodName => $entry) {
                if ($targetMethodName === $targetMethod) {
                    $methods[] = [
                        'pluginClass' => $plugin->pluginClass,
                        'method' => $entry['pluginMethod'],
                        'sortOrder' => $entry['sortOrder'],
                        'subject' => $entry['subject'] ?? false,
                    ];
                }
            }
        }

        // Sort by sortOrder (lower values run first)
        usort($methods, fn (array $a, array $b) => $a['sortOrder'] <=> $b['sortOrder']);

        return $methods;
    }
}
