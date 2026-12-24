<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Marko\Core\Exceptions\PluginException;
use PropertyHookType;
use ReflectionClass;
use ReflectionException;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use UnitEnum;

/**
 * Generates the classes that put plugins around a service.
 *
 * A generated class runs the plugins of a list of targets: interfaces of the object, and classes.
 *
 * An interface wrapper implements one plugged interface and intercepts its methods. Given the
 * concrete class behind it, the wrapper also implements that class's other interfaces, so the
 * proxy still satisfies type checks against them. A method of one of those goes through the
 * plugins when any target hooks it, and calls the target directly otherwise; a method the first
 * interface also declares stays intercepted.
 *
 * A method of the plugged interface with a by-reference parameter or a by-reference return is
 * passed straight to the target, keeping its `&`. Plugins work on values, so the registry refuses
 * a hook on such a method.
 *
 * The wrapper declares the properties of the plugged interface and of the other interfaces it keeps,
 * with the hooks the interfaces ask for, and passes reads and writes on to the target. Plugins do not
 * run for properties.
 *
 * A plugged interface that is not among the targets is left out, since its plugins would not run.
 * PluginInterceptor passes every plugged target of the object.
 *
 * An other interface is left out when it, or a parent the plugged interface does not cover, is
 * internal to PHP or has plugins of its own without being a target; when one of its methods is a
 * constructor, is static, returns by reference, uses a reserved name, returns static or has an
 * object default; or when a method signature, a constant or a property declaration clashes with one
 * already emitted (plugged interface first, then the other interfaces by name; those without a
 * property of their own are checked first, so that one with a property never pushes them out).
 * Method names are compared in lower case, as PHP does. A declaration the wrapper cannot reproduce
 * would be a fatal error in eval(), so each interface is checked by reflection before any code is
 * generated.
 */
class InterceptorClassGenerator
{
    /**
     * @var array<string, string> Generated class names, keyed by everything that shapes the class
     */
    private array $cache = [];

    /**
     * @var array<string>|null Cache of reservedWrapperMethods()
     */
    private ?array $reservedWrapperMethods = null;

    /**
     * @var array<string>|null Cache of reservedSubclassMethods()
     */
    private ?array $reservedSubclassMethods = null;

    /**
     * Generate and eval an interface wrapper class, returning the generated class name.
     *
     * @param class-string $interfaceName
     * @param class-string|null $concreteClass The class behind the interface; its other interfaces
     *     are kept where the wrapper can reproduce them
     * @param list<class-string> $pluginTargets The targets whose plugins the wrapper runs; empty
     *     means the interface itself
     * @throws PluginException|ReflectionException
     */
    public function generateInterfaceWrapper(
        string $interfaceName,
        PluginRegistry $pluginRegistry,
        ?string $concreteClass = null,
        array $pluginTargets = [],
    ): string {
        $cacheKey = implode(':', [
            'wrapper',
            $interfaceName,
            $concreteClass,
            implode(',', $pluginTargets),
            implode(',', $this->hookedNames($pluginTargets, $pluginRegistry)),
        ]);

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $code = $this->generateInterfaceWrapperCode($interfaceName, $pluginRegistry, $concreteClass, $pluginTargets);
        $className = $this->extractClassName($code);

        if (!class_exists($className)) {
            $this->loadCode($code);
        }

        $this->cache[$cacheKey] = $className;

        return $className;
    }

    /**
     * Generate the PHP code string for an interface wrapper class.
     *
     * @param class-string $interfaceName
     * @param class-string|null $concreteClass The class behind the interface; its other interfaces
     *     are kept where the wrapper can reproduce them
     * @param list<class-string> $pluginTargets The targets whose plugins the wrapper runs; empty
     *     means the interface itself
     * @throws PluginException|ReflectionException
     */
    public function generateInterfaceWrapperCode(
        string $interfaceName,
        PluginRegistry $pluginRegistry,
        ?string $concreteClass = null,
        array $pluginTargets = [],
    ): string {
        $reflection = new ReflectionClass($interfaceName);
        $this->assertWrappable($reflection);
        $otherInterfaces = $this->collectOtherInterfaces(
            $reflection,
            $concreteClass,
            $pluginRegistry,
            $pluginTargets,
        );
        $methods = [];

        foreach ($this->collectInterfaceMethods($reflection) as $method) {
            $methods[strtolower($method->getName())] = $this->hasReference($method)
                ? $this->generateDelegatedMethod($method)
                : $this->generateWrapperMethod($method);
        }

        $hookedNames = $this->hookedNames($pluginTargets, $pluginRegistry);
        $interceptedOfOthers = [];

        foreach ($otherInterfaces as $otherInterface) {
            foreach ($this->collectInterfaceMethods(new ReflectionClass($otherInterface)) as $method) {
                $name = strtolower($method->getName());

                if (isset($methods[$name])) {
                    continue;
                }

                $isHooked = in_array($name, $hookedNames, true);
                $methods[$name] = $isHooked
                    ? $this->generateWrapperMethod($method)
                    : $this->generateDelegatedMethod($method);

                if ($isHooked) {
                    $interceptedOfOthers[] = $name;
                }
            }
        }

        $className = $this->buildWrapperName($interfaceName, $otherInterfaces, $interceptedOfOthers);
        $implements = implode(', ', array_map(
            fn (string $name) => '\\' . $name,
            [$interfaceName, ...$otherInterfaces],
        ));
        $memberCode = implode("\n\n", [
            ...$this->collectWrapperProperties($reflection, $otherInterfaces),
            ...$methods,
        ]);

        return <<<PHP
        class $className extends \\Marko\\Core\\Plugin\\AbstractInterfaceInterceptor implements $implements, \\Marko\\Core\\Plugin\\PluginInterceptedInterface
        {
        $memberCode
        }
        PHP;
    }

    /**
     * Whether a wrapper can be built for a plugged interface.
     *
     * @param class-string $interfaceName
     * @throws ReflectionException
     */
    public function canWrap(
        string $interfaceName,
    ): bool {
        return !array_any(
            new ReflectionClass($interfaceName)->getMethods(),
            fn (ReflectionMethod $method) => $this->wrapperRefusalReason($method) !== null,
        );
    }

    /**
     * Refuse a plugged interface with a method the wrapper cannot declare: the generated class
     * would be a fatal error in eval(), which cannot be caught.
     *
     * @param ReflectionClass<object> $interface
     * @throws PluginException
     */
    private function assertWrappable(
        ReflectionClass $interface,
    ): void {
        foreach ($interface->getMethods() as $method) {
            $reason = $this->wrapperRefusalReason($method);

            if ($reason !== null) {
                throw PluginException::cannotWrapInterfaceMethod(
                    interface: $interface->getName(),
                    method: $method->getName(),
                    reason: $reason,
                );
            }
        }
    }

    /**
     * Why a method of a plugged interface cannot be declared on its wrapper, or null when it can.
     */
    private function wrapperRefusalReason(
        ReflectionMethod $method,
    ): ?string {
        $name = strtolower($method->getName());

        return match (true) {
            in_array($name, $this->reservedWrapperMethods(), true) => 'has a name the interceptor uses itself',
            $method->isStatic() => 'is static, so there is no target object to call it on',
            $name === '__construct' => 'is a constructor, and the interceptor is built without arguments',
            default => null,
        };
    }

    /**
     * The method names an interface wrapper already has: every method of its parent class that is not
     * private, and every method of the marker interface. A private method of the parent class does not
     * collide with a public method of the wrapper.
     *
     * @return array<string> In lower case, as PHP compares method names
     */
    private function reservedWrapperMethods(): array
    {
        return $this->reservedWrapperMethods ??= array_values(array_unique(array_map(
            fn (ReflectionMethod $method) => strtolower($method->getName()),
            [
                ...array_filter(
                    new ReflectionClass(AbstractInterfaceInterceptor::class)->getMethods(),
                    fn (ReflectionMethod $method) => !$method->isPrivate(),
                ),
                ...new ReflectionClass(PluginInterceptedInterface::class)->getMethods(),
            ],
        )));
    }

    /**
     * Generate and eval a concrete subclass, returning the generated class name.
     *
     * @param class-string $targetClass
     * @param list<class-string> $pluginTargets The targets whose plugins the subclass runs; empty
     *     means the class itself
     * @throws PluginException|ReflectionException
     */
    public function generateConcreteSubclass(
        string $targetClass,
        PluginRegistry $pluginRegistry,
        array $pluginTargets = [],
    ): string {
        $pluggedMethods = $this->hookedNames($pluginTargets ?: [$targetClass], $pluginRegistry);
        sort($pluggedMethods);
        $cacheKey = 'subclass:' . $targetClass . ':' . implode(',', $pluggedMethods);

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $code = $this->generateConcreteSubclassCode($targetClass, $pluginRegistry, $pluginTargets);
        $className = $this->extractClassName($code);

        if (!class_exists($className)) {
            $this->loadCode($code);
        }

        $this->cache[$cacheKey] = $className;

        return $className;
    }

    /**
     * Generate the PHP code string for a concrete subclass.
     *
     * @param class-string $targetClass
     * @param list<class-string> $pluginTargets The targets whose plugins the subclass runs; empty
     *     means the class itself
     * @throws PluginException|ReflectionException
     */
    public function generateConcreteSubclassCode(
        string $targetClass,
        PluginRegistry $pluginRegistry,
        array $pluginTargets = [],
    ): string {
        $reflection = new ReflectionClass($targetClass);

        if ($reflection->isFinal()) {
            throw PluginException::cannotInterceptFinal($targetClass);
        }

        $reservedMember = $this->findReservedMember($reflection);

        if ($reservedMember !== null) {
            throw PluginException::reservedMemberName(targetClass: $targetClass, member: $reservedMember);
        }

        $pluggedMethods = $this->hookedNames($pluginTargets ?: [$targetClass], $pluginRegistry);
        sort($pluggedMethods);
        $methodsHash = substr(md5(implode(',', $pluggedMethods)), 0, 8);
        $className = $this->buildClassName($targetClass) . '_' . $methodsHash;

        $hookedMethods = $this->hookedMethods($reflection, $pluggedMethods);

        // A hook on an interface can name a method that the class declares in a way no subclass can override
        foreach ($hookedMethods as $method) {
            $reason = $this->overrideRefusalReason($method);

            if ($reason !== null) {
                throw PluginException::cannotOverrideHookedMethod(
                    targetClass: $targetClass,
                    method: $method->getName(),
                    reason: $reason,
                );
            }
        }

        $methodCode = implode("\n\n", array_map($this->generateSubclassMethod(?), $hookedMethods));

        $readonly = $reflection->isReadOnly()
            ? 'readonly '
            : '';

        return <<<PHP
        {$readonly}class $className extends \\$targetClass implements \\Marko\\Core\\Plugin\\PluginInterceptedInterface
        {
            use \\Marko\\Core\\Plugin\\PluginInterception;

        $methodCode
        }
        PHP;
    }

    /**
     * Check whether a subclass of a class can carry the plugins of the targets.
     *
     * A subclass is refused when the class is final or anonymous, is itself an interceptor (a second
     * use of the trait would override the first one's methods), is or extends a class internal to
     * PHP (copyProperties() cannot copy internal state), or uses a name the interception trait
     * declares. It is also refused when a hooked method, as the class declares it, is final, returns
     * or takes a parameter by reference, returns never or has an object default: the generated
     * method would be a fatal error in eval(), which cannot be caught.
     *
     * @param class-string $class
     * @param list<class-string> $pluginTargets
     * @throws ReflectionException
     */
    public function canExtend(
        string $class,
        array $pluginTargets,
        PluginRegistry $pluginRegistry,
    ): bool {
        $reflection = new ReflectionClass($class);

        return !$reflection->isFinal()
            && !$reflection->isAnonymous()
            && !$reflection->implementsInterface(PluginInterceptedInterface::class)
            && !$this->extendsInternalClass($reflection)
            && $this->findReservedMember($reflection) === null
            && !array_any(
                $this->hookedMethods($reflection, $this->hookedNames($pluginTargets, $pluginRegistry)),
                $this->cannotBeOverridden(?),
            );
    }

    /**
     * The public, non-static methods of a class that carry a plugin hook, constructor excluded.
     *
     * @param ReflectionClass<object> $reflection
     * @param list<string> $pluggedMethods In lower case
     *
     * @return array<ReflectionMethod>
     */
    private function hookedMethods(
        ReflectionClass $reflection,
        array $pluggedMethods,
    ): array {
        return array_filter(
            $reflection->getMethods(ReflectionMethod::IS_PUBLIC),
            fn (ReflectionMethod $m) => in_array(strtolower($m->getName()), $pluggedMethods, true)
                && !$m->isConstructor()
                && !$m->isStatic(),
        );
    }

    /**
     * Check if the class, or any parent, is internal to PHP.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function extendsInternalClass(
        ReflectionClass $reflection,
    ): bool {
        for ($class = $reflection; $class !== false; $class = $class->getParentClass()) {
            if ($class->isInternal()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name of a non-private method or property of the class that the interception trait also
     * declares, or null when there is none.
     *
     * @param ReflectionClass<object> $reflection
     */
    private function findReservedMember(
        ReflectionClass $reflection,
    ): ?string {
        $reservedMethods = $this->reservedSubclassMethods();
        $method = array_find(
            $reflection->getMethods(),
            fn (ReflectionMethod $m) => !$m->isPrivate()
                && in_array(strtolower($m->getName()), $reservedMethods, true),
        );

        if ($method !== null) {
            return $method->getName();
        }

        $property = array_find(
            $reflection->getProperties(),
            fn (ReflectionProperty $p) => !$p->isPrivate()
                && in_array($p->getName(), $this->reservedSubclassProperties(), true),
        );

        return $property?->getName();
    }

    /**
     * The property names a subclass gets from the interception trait, private ones too, as written.
     *
     * @return array<string>
     */
    private function reservedSubclassProperties(): array
    {
        return array_map(
            fn (ReflectionProperty $property) => $property->getName(),
            new ReflectionClass(PluginInterception::class)->getProperties(),
        );
    }

    /**
     * The method names a subclass gets from the interception trait, private ones too, in lower case.
     *
     * @return array<string>
     */
    private function reservedSubclassMethods(): array
    {
        return $this->reservedSubclassMethods ??= array_map(
            fn (ReflectionMethod $method) => strtolower($method->getName()),
            new ReflectionClass(PluginInterception::class)->getMethods(),
        );
    }

    /**
     * Check if a generated override of a method would be a fatal error.
     *
     * @throws ReflectionException
     */
    private function cannotBeOverridden(
        ReflectionMethod $method,
    ): bool {
        return $this->overrideRefusalReason($method) !== null
            || array_any($method->getParameters(), $this->hasObjectDefault(?));
    }

    /**
     * Why a generated override of a method would be a fatal error, or null when it would not. Object
     * defaults are left to the rendering of the parameter, which names it.
     */
    private function overrideRefusalReason(
        ReflectionMethod $method,
    ): ?string {
        $returnType = $method->getReturnType();

        return match (true) {
            $method->isFinal() => 'is final',
            $method->returnsReference() => 'returns by reference',
            $returnType instanceof ReflectionNamedType
                && $returnType->getName() === 'never' => 'never returns',
            array_any(
                $method->getParameters(),
                fn (ReflectionParameter $p) => $p->isPassedByReference(),
            ) => 'has a parameter passed by reference',
            default => null,
        };
    }

    /**
     * Load generated PHP code via eval.
     */
    private function loadCode(
        string $code,
    ): void {
        eval($code);
    }

    /**
     * Build a deterministic class name for the given target.
     */
    private function buildClassName(
        string $targetClass,
    ): string {
        $sanitized = str_replace('\\', '_', $targetClass);
        $hash = substr(md5($targetClass), 0, 8);

        return "Marko_Interceptor_{$sanitized}_$hash";
    }

    /**
     * Build the class name of a wrapper. It names everything that shapes the code: the interface,
     * the other interfaces it keeps, and those of their methods it intercepts.
     *
     * @param list<class-string> $otherInterfaces
     * @param list<string> $interceptedOfOthers
     */
    private function buildWrapperName(
        string $interfaceName,
        array $otherInterfaces,
        array $interceptedOfOthers,
    ): string {
        $className = $this->buildClassName($interfaceName);

        if ($otherInterfaces === []) {
            return $className;
        }

        $shape = implode(',', $otherInterfaces);

        if ($interceptedOfOthers !== []) {
            sort($interceptedOfOthers);
            $shape .= ':' . implode(',', $interceptedOfOthers);
        }

        return $className . '_' . substr(md5($shape), 0, 8);
    }

    /**
     * Extract the class name from a generated code snippet.
     */
    private function extractClassName(
        string $code,
    ): string {
        preg_match('/class (Marko_Interceptor_\S+)\s/', $code, $matches);

        return $matches[1];
    }

    /**
     * Collect the other interfaces of the concrete class that the wrapper keeps, sorted by name.
     *
     * The plugged interface, its parents and the marker interface are already on the wrapper.
     * Each remaining interface is kept only if canKeepInterface() accepts it and it does not
     * clash with the plugged interface or one already kept.
     *
     * @param ReflectionClass<object> $pluggedInterface
     * @param class-string|null $concreteClass
     * @param list<class-string> $pluginTargets
     *
     * @return array<class-string>
     * @throws PluginException|ReflectionException
     */
    private function collectOtherInterfaces(
        ReflectionClass $pluggedInterface,
        ?string $concreteClass,
        PluginRegistry $pluginRegistry,
        array $pluginTargets,
    ): array {
        if ($concreteClass === null) {
            return [];
        }

        $excluded = $this->coveredInterfaces($pluggedInterface);
        $others = array_values(array_filter(
            array_diff(class_implements($concreteClass), $excluded),
            $this->canKeepInterface(?, $excluded, $pluginRegistry, $pluginTargets),
        ));
        sort($others);

        return $this->dropClashingInterfaces($pluggedInterface, $others, $excluded);
    }

    /**
     * Drop each interface that declares a method already emitted with a different signature,
     * a constant already declared by a different emitted interface, or a property already
     * emitted with a different declaration.
     *
     * @param ReflectionClass<object> $pluggedInterface
     * @param array<class-string> $candidates Sorted by name
     * @param array<class-string> $coveredInterfaces The plugged interface, its parents and the marker interface
     *
     * @return array<class-string>
     * @throws PluginException|ReflectionException
     */
    private function dropClashingInterfaces(
        ReflectionClass $pluggedInterface,
        array $candidates,
        array $coveredInterfaces,
    ): array {
        $signatures = $this->collectSignatures($pluggedInterface);
        $constantOwners = $this->collectConstantOwners($pluggedInterface);
        $emittedProperties = $this->collectDeclaredProperties($pluggedInterface, []);
        $declaredProperties = [];

        foreach ($candidates as $candidate) {
            $declaredProperties[$candidate] = $this->collectDeclaredProperties(
                new ReflectionClass($candidate),
                $coveredInterfaces,
            );
        }

        // Checked first, so that an interface with a property never pushes out one without
        $withoutProperties = array_filter($candidates, fn (string $name) => $declaredProperties[$name] === []);
        $kept = [];

        foreach ([...$withoutProperties, ...array_diff($candidates, $withoutProperties)] as $candidate) {
            $candidateReflection = new ReflectionClass($candidate);
            $candidateSignatures = $this->collectSignatures($candidateReflection);
            $candidateOwners = $this->collectConstantOwners($candidateReflection);
            $candidateProperties = $declaredProperties[$candidate];

            if (
                array_any(
                    $candidateSignatures,
                    fn (string $signature, string $name) => isset($signatures[$name])
                        && $signatures[$name] !== $signature,
                )
                || array_any(
                    $candidateOwners,
                    fn (string $owner, string $name) => isset($constantOwners[$name])
                        && $constantOwners[$name] !== $owner,
                )
                || array_any(
                    $candidateProperties,
                    fn (array $declarations, string $name) => count($declarations) > 1
                        || (
                            isset($emittedProperties[$name])
                            && !isset($emittedProperties[$name][array_key_first($declarations)])
                        ),
                )
            ) {
                continue;
            }

            $signatures += $candidateSignatures;
            $constantOwners += $candidateOwners;
            $emittedProperties += $candidateProperties;
            $kept[] = $candidate;
        }

        sort($kept);

        return $kept;
    }

    /**
     * The plugged interface, its parents and the marker interface: what the wrapper implements
     * before any other interface is added.
     *
     * @param ReflectionClass<object> $pluggedInterface
     *
     * @return array<class-string>
     */
    private function coveredInterfaces(
        ReflectionClass $pluggedInterface,
    ): array {
        return [
            ...$pluggedInterface->getInterfaceNames(),
            $pluggedInterface->getName(),
            PluginInterceptedInterface::class,
        ];
    }

    /**
     * The generated properties of the wrapper: those of the plugged interface and its parents
     * first, then those the kept interfaces add, by name. A property that several interfaces
     * declare is emitted once, with the hooks all of them ask for.
     *
     * @param ReflectionClass<object> $pluggedInterface
     * @param array<class-string> $otherInterfaces
     *
     * @return array<string>
     * @throws PluginException|ReflectionException
     */
    private function collectWrapperProperties(
        ReflectionClass $pluggedInterface,
        array $otherInterfaces,
    ): array {
        $declarations = [];

        foreach ($pluggedInterface->getProperties() as $property) {
            $declarations[$property->getName()][] = $property;
        }

        $added = [];

        foreach ($otherInterfaces as $otherInterface) {
            foreach (new ReflectionClass($otherInterface)->getProperties() as $property) {
                $added[$property->getName()][] = $property;
            }
        }

        ksort($added);

        foreach ($added as $name => $properties) {
            $declarations[$name] = [...($declarations[$name] ?? []), ...$properties];
        }

        return array_values(array_map($this->renderEmitted(?), $declarations));
    }

    /**
     * Map each property name that an interface or a parent not covered declares to its rendered
     * declarations: more than one means that two parents declare it differently.
     *
     * A declaration counts with the hooks its own interface declares.
     *
     * @param ReflectionClass<object> $interface
     * @param array<class-string> $coveredInterfaces
     *
     * @return array<string, array<string, true>>
     * @throws PluginException|ReflectionException
     */
    private function collectDeclaredProperties(
        ReflectionClass $interface,
        array $coveredInterfaces,
    ): array {
        $declared = [];

        foreach ([$interface->getName(), ...array_values(class_implements($interface->getName()))] as $name) {
            if (in_array($name, $coveredInterfaces, true)) {
                continue;
            }

            foreach (new ReflectionClass($name)->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === $name) {
                    $declared[$property->getName()][$this->renderDeclaration($property)] = true;
                }
            }
        }

        return $declared;
    }

    /**
     * Map each constant name of an interface to the interface that declares it.
     *
     * @param ReflectionClass<object> $interface
     *
     * @return array<string, string>
     */
    private function collectConstantOwners(
        ReflectionClass $interface,
    ): array {
        $owners = [];

        foreach ($interface->getReflectionConstants() as $constant) {
            $owners[$constant->getName()] = $constant->getDeclaringClass()->getName();
        }

        return $owners;
    }

    /**
     * Map each method name of an interface to its delegated signature.
     *
     * @param ReflectionClass<object> $interface
     *
     * @return array<string, string>
     * @throws PluginException|ReflectionException
     */
    private function collectSignatures(
        ReflectionClass $interface,
    ): array {
        $signatures = [];

        foreach ($this->collectInterfaceMethods($interface) as $method) {
            $signatures[strtolower($method->getName())] = $this->renderParameters($method)
                . $this->renderReturnType($method);
        }

        return $signatures;
    }

    /**
     * Decide whether the wrapper can safely implement another interface of the concrete class.
     *
     * Refused when the interface or any parent is internal to PHP, when it or an uncovered parent
     * has plugins of its own and is no target (delegating would skip them), or when any of its
     * methods is a constructor or unreproducible. Deciding here, by reflection, avoids a fatal error
     * in eval().
     *
     * @param class-string $interface
     * @param array<class-string> $coveredInterfaces The plugged interface, its parents and the marker interface
     * @param list<class-string> $pluginTargets
     * @throws ReflectionException
     */
    private function canKeepInterface(
        string $interface,
        array $coveredInterfaces,
        PluginRegistry $pluginRegistry,
        array $pluginTargets,
    ): bool {
        $hierarchy = [$interface, ...array_values(class_implements($interface))];

        if (array_any($hierarchy, fn (string $name) => new ReflectionClass($name)->isInternal())) {
            return false;
        }

        if (array_any(
            array_diff($hierarchy, $coveredInterfaces, $pluginTargets),
            $pluginRegistry->hasPluginsFor(?),
        )) {
            return false;
        }

        $reflection = new ReflectionClass($interface);

        // An inherited constructor of an interface is no constructor to reflection, so look by name
        return !array_any(
            $reflection->getMethods(),
            fn (ReflectionMethod $method) => strtolower($method->getName()) === '__construct',
        )
            && !array_any(
                $this->collectInterfaceMethods($reflection),
                $this->isUnreproducible(?),
            );
    }

    /**
     * Check if a method of an other interface has a shape that keeps the interface off the wrapper.
     *
     * Refused are static methods, by-reference returns, names the interceptor uses itself, static
     * return types, and object defaults, which cannot be rendered as a constant expression.
     *
     * @throws ReflectionException
     */
    private function isUnreproducible(
        ReflectionMethod $method,
    ): bool {
        return $method->isStatic()
            || $method->returnsReference()
            || in_array(strtolower($method->getName()), $this->reservedWrapperMethods(), true)
            || $this->containsStaticType($method->getReturnType())
            || array_any($method->getParameters(), $this->hasObjectDefault(?));
    }

    /**
     * Check if a type is or contains `static`.
     */
    private function containsStaticType(
        ?ReflectionType $type,
    ): bool {
        if ($type instanceof ReflectionNamedType) {
            return $type->getName() === 'static';
        }

        if (
            $type instanceof ReflectionUnionType
            || $type instanceof ReflectionIntersectionType
        ) {
            return array_any($type->getTypes(), $this->containsStaticType(?));
        }

        return false;
    }

    /**
     * Check if a parameter default is, or holds, an object that renderValue() would refuse.
     *
     * @throws ReflectionException
     */
    private function hasObjectDefault(
        ReflectionParameter $param,
    ): bool {
        return !$param->isVariadic()
            && $param->isOptional()
            && $param->isDefaultValueAvailable()
            && $this->containsObject($param->getDefaultValue());
    }

    private function containsObject(
        mixed $value,
    ): bool {
        if (is_array($value)) {
            return array_any($value, $this->containsObject(?));
        }

        return is_object($value)
            && !($value instanceof UnitEnum);
    }

    /**
     * Collect all methods from a reflected interface, including inherited ones.
     *
     * @param ReflectionClass<object> $reflection
     *
     * @return array<ReflectionMethod>
     */
    private function collectInterfaceMethods(
        ReflectionClass $reflection,
    ): array {
        return array_filter(
            $reflection->getMethods(),
            fn (ReflectionMethod $m) => !$m->isConstructor(),
        );
    }

    /**
     * Generate a single intercepted method for the interface wrapper strategy.
     *
     * @throws PluginException|ReflectionException
     */
    private function generateWrapperMethod(
        ReflectionMethod $method,
    ): string {
        $name = $method->getName();
        $params = $this->renderParameters($method);
        $returnType = $this->renderReturnType($method);
        $args = $this->renderArgumentsArray($method);

        $returnsStatic = $this->containsStaticType($method->getReturnType())
            ? ', true'
            : '';
        $callArguments = "'$name', $args$returnsStatic";
        $body = $this->returnsNothing($method)
            ? "\$this->interceptCall($callArguments);"
            : "return \$this->interceptCall($callArguments);";

        return <<<PHP
                public function $name($params)$returnType
                {
                    $body
                }
        PHP;
    }

    /**
     * Generate a property with the given hooks. Reads and writes go to the target. Plugins do not
     * run for properties.
     *
     * @throws PluginException|ReflectionException
     */
    private function generateWrapperProperty(
        ReflectionProperty $property,
        ?ReflectionMethod $getHook,
        ?ReflectionMethod $setHook,
        bool $setAcceptsMixed = false,
    ): string {
        $name = $property->getName();
        $type = $property->hasType()
            ? $this->renderType($property->getType()) . ' '
            : '';
        $hooks = [];

        if ($getHook !== null) {
            $reference = $getHook->returnsReference() ? '&' : '';
            $hooks[] = "{$reference}get { return \$this->getPluginTarget()->$name; }";
        }

        if ($setHook !== null) {
            $parameter = $setHook->getParameters()[0];
            $renderedParameter = $setAcceptsMixed
                ? 'mixed $' . $parameter->getName()
                : $this->renderParameter($parameter);
            $hooks[] = 'set(' . $renderedParameter . ') { $this->getPluginTarget()->' . $name
                . ' = $' . $parameter->getName() . '; }';
        }

        $hookCode = implode("\n            ", $hooks);

        return <<<PHP
                public $type\$$name {
                    $hookCode
                }
        PHP;
    }

    /**
     * Render a property with the hooks its own interface declares, to compare declarations.
     *
     * PHP also shows a hook of another interface on the property of a parent once an interface that
     * extends both is loaded, and that hook says nothing about what the parent asks for.
     *
     * @throws PluginException|ReflectionException
     */
    private function renderDeclaration(
        ReflectionProperty $property,
    ): string {
        return $this->generateWrapperProperty(
            $property,
            $this->ownHook($property, PropertyHookType::Get),
            $this->ownHook($property, PropertyHookType::Set),
        );
    }

    /**
     * A hook of a property, or null when the property has none or another interface declares it.
     */
    private function ownHook(
        ReflectionProperty $property,
        PropertyHookType $type,
    ): ?ReflectionMethod {
        $hook = $property->getHook($type);

        return $hook?->getDeclaringClass()->getName() === $property->getDeclaringClass()->getName()
            ? $hook
            : null;
    }

    /**
     * Render the property that satisfies every one of the given declarations of it: the type of the
     * first one, and each hook that any of them has, as PHP shows them.
     *
     * @param non-empty-array<ReflectionProperty> $declarations
     *
     * @throws PluginException|ReflectionException
     */
    private function renderEmitted(
        array $declarations,
    ): string {
        $hook = fn (PropertyHookType $type): ?ReflectionMethod => array_find(
            array_map(fn (ReflectionProperty $p) => $p->getHook($type), $declarations),
            fn (?ReflectionMethod $found) => $found !== null,
        );

        $emitted = array_first($declarations);
        $setHook = $hook(PropertyHookType::Set);

        return $this->generateWrapperProperty(
            $emitted,
            $hook(PropertyHookType::Get),
            $setHook,
            $setHook !== null
                && $this->declaresOtherType($setHook, $emitted),
        );
    }

    /**
     * Check if the interface that declares a set hook declares the property with another type than
     * the emitted property has, which another interface gives. The hook parameter then cannot take
     * the type of the hook, since it has to accept the type of the property.
     *
     * @throws ReflectionException
     */
    private function declaresOtherType(
        ReflectionMethod $setHook,
        ReflectionProperty $emitted,
    ): bool {
        $hookOwner = $setHook->getDeclaringClass();

        return $hookOwner->getName() !== $emitted->getDeclaringClass()->getName()
            && $this->renderType($hookOwner->getProperty($emitted->getName())->getType())
                !== $this->renderType($emitted->getType());
    }

    /**
     * Generate a method that calls the target directly, bypassing the plugin chain.
     *
     * @throws PluginException|ReflectionException
     */
    private function generateDelegatedMethod(
        ReflectionMethod $method,
    ): string {
        $name = $method->getName();
        $params = $this->renderParameters($method);
        $returnType = $this->renderReturnType($method);
        $reference = $method->returnsReference() ? '&' : '';
        $args = implode(', ', array_map(
            fn (ReflectionParameter $p) => ($p->isVariadic() ? '...' : '') . '$' . $p->getName(),
            $method->getParameters(),
        ));
        $call = "\$this->getPluginTarget()->$name($args)";
        $body = match (true) {
            $this->returnsNothing($method) => "$call;",
            $this->containsStaticType(
                $method->getReturnType(),
            ) => "\$result = \$this->keepInterceptor($call);\n        return \$result;",
            default => "return $call;",
        };

        return <<<PHP
                public function $reference$name($params)$returnType
                {
                    $body
                }
        PHP;
    }

    /**
     * Check if a method has a by-reference parameter or returns by reference.
     */
    private function hasReference(
        ReflectionMethod $method,
    ): bool {
        return $method->returnsReference()
            || array_any($method->getParameters(), fn (ReflectionParameter $p) => $p->isPassedByReference());
    }

    /**
     * Generate a single overridden method for the concrete subclass strategy.
     *
     * @throws PluginException|ReflectionException
     */
    private function generateSubclassMethod(
        ReflectionMethod $method,
    ): string {
        $name = $method->getName();
        $params = $this->renderParameters($method);
        $returnType = $this->renderReturnType($method);
        $args = $this->renderArgumentsArray($method);

        $isVoid = $this->isVoidReturn($method);
        $body = $isVoid
            ? "\$this->interceptParentCall('$name', $args, fn(...\$_args) => parent::$name(...\$_args));"
            : "return \$this->interceptParentCall('$name', $args, fn(...\$_args) => parent::$name(...\$_args));";

        return <<<PHP
                public function $name($params)$returnType
                {
                    $body
                }
        PHP;
    }

    /**
     * Render method parameters as a string for a method signature.
     *
     * @throws PluginException|ReflectionException
     */
    private function renderParameters(
        ReflectionMethod $method,
    ): string {
        return implode(', ', array_map(
            $this->renderParameter(?),
            $method->getParameters(),
        ));
    }

    /**
     * Render a single parameter declaration.
     *
     * The by-reference marker is always kept, so the declaration matches the interface or the
     * parent class.
     *
     * @throws PluginException|ReflectionException
     */
    private function renderParameter(
        ReflectionParameter $param,
    ): string {
        $parts = [];

        if ($param->hasType()) {
            $parts[] = $this->renderType($param->getType());
        }

        $referencePrefix = $param->isPassedByReference()
            ? '&'
            : '';
        $variadicPrefix = $param->isVariadic() ? '...' : '';
        $parts[] = $referencePrefix . $variadicPrefix . '$' . $param->getName();

        if (
            !$param->isVariadic()
            && $param->isOptional()
            && $param->isDefaultValueAvailable()
        ) {
            $parts[] = '= ' . $this->renderDefaultValue($param);
        }

        return implode(' ', $parts);
    }

    /**
     * Render the return type annotation string (e.g. ": string").
     */
    private function renderReturnType(
        ReflectionMethod $method,
    ): string {
        if (!$method->hasReturnType()) {
            return '';
        }

        return ': ' . $this->renderType($method->getReturnType());
    }

    /**
     * Render a ReflectionType to its string representation.
     */
    private function renderType(
        ReflectionNamedType|ReflectionUnionType|ReflectionIntersectionType|ReflectionType|null $type,
    ): string {
        if ($type === null) {
            return '';
        }

        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();

            if (
                !$type->isBuiltin()
                && $name !== 'self'
                && $name !== 'static'
                && $name !== 'parent'
            ) {
                $name = '\\' . $name;
            }

            return ($type->allowsNull() && $name !== 'null' && $name !== 'mixed')
                ? '?' . $name
                : $name;
        }

        if ($type instanceof ReflectionUnionType) {
            return implode('|', array_map(
                fn (ReflectionType $member): string => $member instanceof ReflectionIntersectionType
                    ? '(' . $this->renderType($member) . ')'
                    : $this->renderType($member),
                $type->getTypes(),
            ));
        }

        if ($type instanceof ReflectionIntersectionType) {
            return implode('&', array_map(
                $this->renderType(?),
                $type->getTypes(),
            ));
        }

        return (string) $type;
    }

    /**
     * Render the default value of a parameter as a PHP constant expression.
     *
     * The evaluated value is rendered rather than the original source expression: constant
     * references such as self::X, parent::X, private constants or unqualified global constants
     * do not resolve correctly from the generated class, but their (immutable) values do.
     *
     * @throws PluginException|ReflectionException
     */
    private function renderDefaultValue(
        ReflectionParameter $param,
    ): string {
        return $this->renderValue($param->getDefaultValue(), $param);
    }

    /**
     * Render a default value (recursively for arrays) as a PHP constant expression.
     *
     * @throws PluginException
     */
    private function renderValue(
        mixed $value,
        ReflectionParameter $param,
    ): string {
        if (is_array($value)) {
            $items = [];

            foreach ($value as $key => $item) {
                $items[] = var_export($key, true) . ' => ' . $this->renderValue($item, $param);
            }

            return '[' . implode(', ', $items) . ']';
        }

        if ($value instanceof UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }

        if (is_object($value)) {
            $method = $param->getDeclaringFunction();
            $class = $param->getDeclaringClass()?->getName() ?? '';

            throw PluginException::unsupportedDefaultValue(
                method: $class . '::' . $method->getName(),
                parameter: $param->getName(),
                objectClass: $value::class,
            );
        }

        // null, bool, int, float and string: var_export produces an exact, eval-safe literal
        // (floats round-trip, strings are escaped for single quotes, backslashes and NUL bytes)
        return var_export($value, true);
    }

    /**
     * Render the arguments array literal passed to interceptCall / interceptParentCall.
     */
    private function renderArgumentsArray(
        ReflectionMethod $method,
    ): string {
        $params = $method->getParameters();

        if ($params === []) {
            return '[]';
        }

        // For variadic, use spread; otherwise named array
        $hasVariadic = array_any($params, fn (ReflectionParameter $p) => $p->isVariadic());

        if ($hasVariadic) {
            $nonVariadic = array_filter($params, fn (ReflectionParameter $p) => !$p->isVariadic());
            $variadicParam = array_find($params, fn (ReflectionParameter $p) => $p->isVariadic());

            $parts = array_map(
                fn (ReflectionParameter $p) => '$' . $p->getName(),
                $nonVariadic,
            );
            $parts[] = '...$' . $variadicParam->getName();

            return '[' . implode(', ', $parts) . ']';
        }

        $parts = array_map(
            fn (ReflectionParameter $p) => '$' . $p->getName(),
            $params,
        );

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * Check if a method returns nothing to its caller: a void or never return type.
     */
    private function returnsNothing(
        ReflectionMethod $method,
    ): bool {
        $type = $method->getReturnType();

        return $type instanceof ReflectionNamedType
            && in_array($type->getName(), ['void', 'never'], true);
    }

    /**
     * Check if a method has a void return type.
     */
    private function isVoidReturn(
        ReflectionMethod $method,
    ): bool {
        if (!$method->hasReturnType()) {
            return false;
        }

        $type = $method->getReturnType();

        return $type instanceof ReflectionNamedType
            && $type->getName() === 'void';
    }

    /**
     * The method names that any of the targets hooks.
     *
     * @param list<class-string> $pluginTargets
     * @return list<string> In lower case, as PHP compares method names
     */
    private function hookedNames(
        array $pluginTargets,
        PluginRegistry $pluginRegistry,
    ): array {
        $names = [];

        foreach ($pluginTargets as $pluginTarget) {
            foreach ($pluginRegistry->getPluginsFor($pluginTarget) as $plugin) {
                foreach (array_keys($plugin->beforeMethods + $plugin->afterMethods) as $method) {
                    $names[strtolower($method)] = true;
                }
            }
        }

        return array_keys($names);
    }
}
