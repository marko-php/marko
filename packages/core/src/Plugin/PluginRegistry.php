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
     * Every plugin of every target, in the order they were registered.
     *
     * @var list<PluginDefinition>
     */
    private array $registered = [];

    private ?PluginArrangement $arrangement = null;

    /**
     * @var array<string, list<class-string>>
     */
    private array $targets = [];

    /**
     * @var array<string, list<array{pluginClass: class-string, method: string, subject: bool,
     *     targetClass: class-string}>>
     */
    private array $targetMethods = [];

    /**
     * Set the order plugins run in. It is given after construction, because it is only known once every
     * plugin has been discovered.
     */
    public function setArrangement(
        PluginArrangement $arrangement,
    ): void {
        $this->arrangement = $arrangement;
        $this->forgetLookups();
    }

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

        $this->plugins[$targetClass][] = $plugin;
        $this->registered[] = $plugin;
        $this->forgetLookups();
    }

    private function forgetLookups(): void
    {
        $this->targets = [];
        $this->targetMethods = [];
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
     * @return array<array{pluginClass: class-string, method: string, subject: bool}>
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
     * @return array<array{pluginClass: class-string, method: string, subject: bool}>
     */
    public function getAfterMethodsFor(
        string $targetClass,
        string $targetMethod,
    ): array {
        return $this->getSortedMethodsFor($targetClass, $targetMethod, 'after');
    }

    /**
     * The plugged targets of an object of $realClass.
     *
     * @param class-string $realClass
     * @param list<string> $boundClasses The names the object is bound under
     * @return list<class-string>
     */
    public function getPluginTargets(
        string $realClass,
        array $boundClasses = [],
    ): array {
        return $this->targets[implode(',', [$realClass, ...$boundClasses])]
            ??= $this->findPluginTargets($realClass, $boundClasses);
    }

    /**
     * @param class-string $realClass
     * @param list<string> $boundClasses
     * @return list<class-string>
     */
    private function findPluginTargets(
        string $realClass,
        array $boundClasses,
    ): array {
        // A closure binding can be put under an interface or under a name such as 'prices'. Interfaces
        // only come from the real class
        $candidates = [
            ...array_values(class_implements($realClass) ?: []),
            ...array_filter(array_diff($boundClasses, [$realClass]), class_exists(?)),
            $realClass,
        ];
        $firstPositions = [];

        foreach ($candidates as $candidate) {
            $position = array_find_key(
                $this->registered,
                fn (PluginDefinition $plugin): bool => $plugin->targetClass === $candidate,
            );

            // A class with only an order list counts too, so that the list is found. Its position does not
            // matter: classes keep the order they are in here
            $hasList = isset($this->arrangement?->classLists[$candidate]);

            if (
                $position !== null
                || $hasList
            ) {
                $firstPositions[$candidate] = $position ?? PHP_INT_MAX;
            }
        }

        // Lists alone plug nothing
        if (!array_any(array_keys($firstPositions), $this->hasPluginsFor(?))) {
            return [];
        }

        return PluginTargetOrder::order($firstPositions);
    }

    /**
     * The plugin methods of one method over several targets, in the order they run.
     *
     * @param list<class-string> $targetClasses As getPluginTargets() gives them
     * @param 'before'|'after' $type
     * @return list<array{pluginClass: class-string, method: string, subject: bool, targetClass: class-string}>
     */
    public function getMethodsForTargets(
        array $targetClasses,
        string $targetMethod,
        string $type,
    ): array {
        // Looked up at every intercepted call
        return $this->targetMethods[implode(',', [...$targetClasses, strtolower($targetMethod), $type])]
            ??= $this->inRunOrder($targetClasses, $targetMethod, $type);
    }

    /**
     * The default order, unless a list on a class of the object sets another.
     *
     * @param list<class-string> $targetClasses
     * @param 'before'|'after' $type
     * @return list<array{pluginClass: class-string, method: string, subject: bool, targetClass: class-string}>
     */
    private function inRunOrder(
        array $targetClasses,
        string $targetMethod,
        string $type,
    ): array {
        $plugins = $this->inDefaultOrder($targetClasses, $targetMethod, $type);

        return $this->arrangement?->inClassOrder($plugins, $targetClasses, $targetMethod, $type) ?? $plugins;
    }

    /**
     * The plugin methods of all targets in the default order, each once.
     *
     * @param list<class-string> $targetClasses
     * @param 'before'|'after' $type
     * @return list<array{pluginClass: class-string, method: string, subject: bool, targetClass: class-string}>
     */
    private function inDefaultOrder(
        array $targetClasses,
        string $targetMethod,
        string $type,
    ): array {
        $firstPositions = [];
        $spellings = [];

        foreach ($targetClasses as $targetClass) {
            $hook = $this->firstHook($targetClass, $targetMethod, $type);

            if ($hook !== null) {
                ['position' => $firstPositions[$targetClass], 'spelling' => $spellings[$targetClass]] = $hook;
            }
        }

        $methods = [];

        foreach (PluginTargetOrder::order($firstPositions) as $targetClass) {
            foreach ($this->getSortedMethodsFor($targetClass, $spellings[$targetClass], $type) as $method) {
                // A plugin of a replaced class is also registered on its replacement: it runs once
                $methods[$method['pluginClass'] . '::' . $method['method']] ??= [
                    ...$method,
                    'targetClass' => $targetClass,
                ];
            }
        }

        return array_values($methods);
    }

    /**
     * The first registered plugin of a target that hooks a method: its position, and how it spells the
     * method. PHP compares method names without case, the order of a target is stored under its own
     * spelling.
     *
     * @param 'before'|'after' $type
     * @return ?array{position: int, spelling: string}
     */
    private function firstHook(
        string $targetClass,
        string $targetMethod,
        string $type,
    ): ?array {
        $property = $type === 'before' ? 'beforeMethods' : 'afterMethods';

        foreach ($this->registered as $position => $plugin) {
            if ($plugin->targetClass !== $targetClass) {
                continue;
            }

            $spelling = array_find(
                array_keys($plugin->$property),
                fn (string $hooked): bool => strcasecmp($hooked, $targetMethod) === 0,
            );

            if ($spelling !== null) {
                return ['position' => $position, 'spelling' => $spelling];
            }
        }

        return null;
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
     * A hooked name that is the method behind a before or after prefix (beforeSave for save) ranks first.
     * Otherwise the names must differ by at most two edits, ignoring case, with at least three letters of the
     * longer name unchanged: indx and index are similar, get and set are not.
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
     * Get the plugin methods of a specific target method, in the order they run.
     *
     * @param 'before'|'after' $type
     * @return array<array{pluginClass: class-string, method: string, subject: bool}>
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
                        'subject' => $entry['subject'] ?? false,
                    ];
                }
            }
        }

        // A plugin the arrangement does not mention runs after the arranged ones. The sort is stable, so
        // equally placed methods stay in registration order
        $positions = $this->arrangement?->positions($targetClass, $targetMethod, $type) ?? [];
        usort(
            $methods,
            fn (array $a, array $b): int => ($positions[$a['pluginClass']] ?? PHP_INT_MAX)
                <=> ($positions[$b['pluginClass']] ?? PHP_INT_MAX),
        );

        return $methods;
    }
}
