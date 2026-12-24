<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Closure;
use Marko\Core\Exceptions\ArgumentException;
use Marko\Core\Exceptions\BindingException;
use Marko\Core\Exceptions\CircularDependencyException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Plugin\PluginInterceptor;
use NoDiscard;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use SensitiveParameter;

class Container implements ContainerInterface, ObjectFactoryInterface
{
    /** @var array<string, bool> */
    private array $shared = [];

    /** @var array<string, bool> */
    private array $resolving = [];

    /** @var array<string, object> */
    private array $instances = [];

    /** @var array<string, string|Closure> */
    private array $bindings = [];

    /** @var array<class-string, array<string, mixed>> */
    private array $arguments = [];

    private ?PluginInterceptor $pluginInterceptor = null;

    private readonly ArgumentResolver $argumentResolver;

    public function __construct(
        private readonly ?PreferenceRegistry $preferenceRegistry = null,
    ) {
        $this->argumentResolver = new ArgumentResolver();
    }

    /**
     * Configure constructor argument values for a class.
     *
     * @param class-string $class
     * @param array<string, mixed> $arguments
     */
    public function setArguments(
        string $class,
        array $arguments,
    ): void {
        $this->arguments[$class] = $arguments;
    }

    /**
     * Check every configured class without instantiating anything.
     *
     * @throws ArgumentException|BindingException|PreferenceConflictException|ReflectionException
     */
    public function validateArguments(): void
    {
        foreach ($this->arguments as $class => $arguments) {
            if ($arguments === []) {
                continue;
            }

            $this->validateConfiguredClass($class);
        }
    }

    /**
     * @param class-string $class
     * @throws ArgumentException|BindingException|PreferenceConflictException|ReflectionException
     */
    private function validateConfiguredClass(
        string $class,
    ): void {
        if (
            !class_exists($class)
            && !interface_exists($class)
        ) {
            throw BindingException::classNotFound($class);
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isInterface()) {
            throw ArgumentException::interfaceKey($class);
        }

        $binding = $this->bindings[$class] ?? null;

        if ($binding instanceof Closure) {
            throw ArgumentException::closureBound($class);
        }

        if (
            $binding !== null
            && $binding !== $class
        ) {
            throw ArgumentException::reboundClass(class: $class, boundTo: $binding);
        }

        $replacement = $this->preferenceRegistry?->getPreference($class);

        if (
            $reflection->isAbstract()
            && (
                $replacement === null
                || $replacement === $class
            )
        ) {
            throw ArgumentException::abstractKey($class);
        }

        $built = $reflection;

        if (
            $replacement !== null
            && $replacement !== $class
        ) {
            $built = new ReflectionClass($replacement);
        }

        $builder = $this->buildingAttribute($built);

        if ($builder !== null) {
            throw ArgumentException::builtByAttribute(class: $built->getName(), attribute: $builder->getName());
        }

        if ($this->buildingAttribute($reflection) === null) {
            $this->validateClassArguments($reflection);
        }

        if ($built !== $reflection) {
            $this->validateClassArguments($built);
        }
    }

    /**
     * The attribute of the class itself that builds it, if any. Attributes of parent classes do not count.
     *
     * @param ReflectionClass<object> $class
     * @return ReflectionAttribute<BuildsInstanceInterface>|null
     */
    private function buildingAttribute(
        ReflectionClass $class,
    ): ?ReflectionAttribute {
        return $class->getAttributes(BuildsInstanceInterface::class, ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;
    }

    public function setPluginInterceptor(
        PluginInterceptor $interceptor,
    ): void {
        $this->pluginInterceptor = $interceptor;
    }

    public function bind(
        string $interface,
        string|Closure $implementation,
    ): void {
        $this->bindings[$interface] = $implementation;
    }

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|ReflectionException|PluginException|PreferenceConflictException
     */
    public function get(
        string $id,
    ): mixed {
        return $this->resolve($id);
    }

    /**
     * Build a new instance of a class, passing the given constructor values by parameter name.
     *
     * Preferences and plugins apply as in get(), but a registered or shared instance is neither used nor replaced.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<string, mixed> $arguments
     * @return T
     * @throws ArgumentException|BindingException|CircularDependencyException|ReflectionException|PluginException|PreferenceConflictException
     */
    public function make(
        string $class,
        #[SensitiveParameter] array $arguments = [],
    ): object {
        /** @var T $instance */
        $instance = $this->build($class, $arguments);

        return $instance;
    }

    /**
     * Whether get() would find an entry: a registered instance, or the Preference of the id (if any)
     * with a binding or an existing class. An enum counts only when an instance or binding provides it.
     *
     * @throws PreferenceConflictException
     */
    public function has(
        string $id,
    ): bool {
        if (isset($this->instances[$id])) {
            return true;
        }

        $target = $this->preferenceRegistry?->getPreference($id) ?? $id;

        return isset($this->bindings[$target])
            || (
                class_exists($target)
                && !enum_exists($target)
            );
    }

    public function singleton(
        string $id,
    ): void {
        $this->shared[$id] = true;
    }

    /**
     * Register a pre-built instance for an interface or class.
     */
    public function instance(
        string $id,
        object $instance,
    ): void {
        $this->instances[$id] = $instance;
    }

    /**
     * Replace the entry for an id and get back a closure that puts the container's instances back.
     *
     * Only the instances are stored: bindings, shared flags and constructor arguments set during the
     * swap stay. Singletons that were already built keep the object they got before the swap. Restoring
     * also drops what instance() registered and what was first resolved during the swap (a connection
     * first opened then is lost, with an in-memory database). Run the closures of nested swaps newest
     * first: an older one run first is undone again by the newer one.
     *
     * @return Closure(): void
     */
    #[NoDiscard]
    public function swap(
        string $id,
        object $instance,
    ): Closure {
        $before = $this->instances;
        $this->instances[$id] = $instance;

        return function () use ($before): void {
            $this->instances = $before;
        };
    }

    /**
     * Instances already resolved, keyed by binding identifier. Never
     * triggers resolution — returns only what has already been built.
     * Pass an interface to return only instances implementing it.
     *
     * @return array<string, object>
     */
    public function resolvedInstances(
        ?string $interface = null,
    ): array {
        if ($interface === null) {
            return $this->instances;
        }

        return array_filter(
            $this->instances,
            fn (object $instance): bool => $instance instanceof $interface,
        );
    }

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|ReflectionException|PluginException|PreferenceConflictException
     */
    public function call(
        Closure $callable,
        #[SensitiveParameter] array $arguments = [],
    ): mixed {
        $reflection = new ReflectionFunction($callable);
        $parameters = $reflection->getParameters();
        $dependencies = [];

        $this->assertArgumentsAreParameters($reflection, $arguments);

        foreach ($parameters as $parameter) {
            if (array_key_exists($parameter->getName(), $arguments)) {
                $dependencies[] = $arguments[$parameter->getName()];
                continue;
            }

            $type = $parameter->getType();

            if (
                !$type instanceof ReflectionNamedType
                || $type->isBuiltin()
            ) {
                if ($parameter->isDefaultValueAvailable()) {
                    $dependencies[] = $parameter->getDefaultValue();
                    continue;
                }
                throw BindingException::unresolvableCallableParameter(
                    parameter: $parameter->getName(),
                    callable: $this->callableName($reflection),
                );
            }

            $typeName = $type->getName();

            if (
                $parameter->isDefaultValueAvailable()
                && $this->cannotBeAutowired($typeName)
            ) {
                $dependencies[] = $parameter->getDefaultValue();
                continue;
            }

            if (
                $type->allowsNull()
                && !$this->has($typeName)
            ) {
                $dependencies[] = null;
                continue;
            }

            $dependencies[] = $this->resolve($typeName);
        }

        return $callable(...$dependencies);
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws BindingException
     */
    private function assertArgumentsAreParameters(
        ReflectionFunction $reflection,
        #[SensitiveParameter] array $arguments,
    ): void {
        $parameterNames = array_map(
            fn (ReflectionParameter $parameter): string => $parameter->getName(),
            $reflection->getParameters(),
        );

        foreach (array_keys($arguments) as $name) {
            if (!in_array($name, $parameterNames, true)) {
                throw BindingException::unknownCallableArgument(
                    argument: (string) $name,
                    callable: $this->callableName($reflection),
                    parameters: $parameterNames,
                );
            }
        }
    }

    private function callableName(
        ReflectionFunction $reflection,
    ): string {
        if ($reflection->isAnonymous()) {
            return $reflection->getName();
        }

        $class = $reflection->getClosureCalledClass();

        return $class !== null
            ? $class->getName() . '::' . $reflection->getName() . '()'
            : $reflection->getName() . '()';
    }

    /**
     * @return array<string, mixed>
     * @throws PreferenceConflictException
     */
    private function effectiveArguments(
        string $class,
    ): array {
        $arguments = $this->arguments[$class] ?? [];

        if ($this->preferenceRegistry === null) {
            return $arguments;
        }

        foreach ($this->preferenceRegistry->replacedClasses($class) as $replaced) {
            $arguments = [...($this->arguments[$replaced] ?? []), ...$arguments];
        }

        return $arguments;
    }

    /**
     * Validate the class's own arguments, then each inherited entry against the class it came from.
     *
     * @param ReflectionClass<object> $class
     * @throws ArgumentException|PreferenceConflictException
     */
    private function validateClassArguments(
        ReflectionClass $class,
    ): void {
        $seen = $this->arguments[$class->getName()] ?? [];

        if ($seen !== []) {
            $this->argumentResolver->validate($class, $seen);
        }

        foreach ($this->preferenceRegistry?->replacedClasses($class->getName()) ?? [] as $replaced) {
            $inherited = array_diff_key($this->arguments[$replaced] ?? [], $seen);

            if ($inherited === []) {
                continue;
            }

            $this->argumentResolver->validate($class, $inherited, $replaced);
            $seen += $inherited;
        }
    }

    /**
     * Whether the container holds nothing for the type and autowiring could never construct it:
     * an enum, or a concrete class whose constructor is not public.
     *
     * Abstract classes are excluded on purpose: an unbound abstract type must keep failing loudly.
     *
     * @throws PreferenceConflictException|ReflectionException
     */
    private function cannotBeAutowired(
        string $typeName,
    ): bool {
        if (
            isset($this->instances[$typeName])
            || isset($this->bindings[$typeName])
            || $this->preferenceRegistry?->getPreference($typeName) !== null
            || !class_exists($typeName)
        ) {
            return false;
        }

        $class = new ReflectionClass($typeName);

        return $class->isEnum()
            || (
                !$class->isAbstract()
                && $class->getConstructor()?->isPublic() === false
            );
    }

    /**
     * Call a Closure binding with the container, then wrap the result.
     *
     * A closure may return a shared object and never receives values, so a make() cannot use it.
     *
     * @throws ArgumentException|ReflectionException|PluginException|PreferenceConflictException
     */
    private function resolveClosureBinding(
        string $originalId,
        string $id,
        Closure $binding,
        bool $forMake,
    ): object {
        if (
            $forMake
            || $this->effectiveArguments($id) !== []
        ) {
            throw ArgumentException::closureBound($id);
        }

        return $this->wrapWithPlugins($originalId, $id, $binding($this));
    }

    /**
     * @throws ArgumentException|BindingException|CircularDependencyException|ReflectionException|PluginException|PreferenceConflictException
     */
    private function resolve(
        string $id,
    ): object {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }

        $instance = $this->build($id);

        if (isset($this->shared[$id])) {
            $this->instances[$id] = $instance;
        }

        return $instance;
    }

    /**
     * Let the attribute of a class build it, then wrap the result.
     *
     * A get() shares the result under the requested id. The attribute never receives values.
     *
     * @param class-string $id
     * @param ReflectionAttribute<BuildsInstanceInterface> $builder
     * @param array<string, mixed>|null $runtimeArguments
     * @throws ArgumentException|CircularDependencyException|ReflectionException|PluginException|PreferenceConflictException
     */
    private function buildThroughAttribute(
        string $originalId,
        string $id,
        ReflectionAttribute $builder,
        #[SensitiveParameter] ?array $runtimeArguments,
    ): object {
        if (
            (
                $runtimeArguments !== null
                && $runtimeArguments !== []
            )
            || $this->effectiveArguments($id) !== []
        ) {
            throw ArgumentException::builtByAttribute(class: $id, attribute: $builder->getName());
        }

        if ($runtimeArguments === null) {
            $this->shared[$originalId] = true;
        }

        $this->resolving[$id] = true;

        try {
            $instance = $builder->newInstance()->build($id, $this);
        } finally {
            unset($this->resolving[$id]);
        }

        return $this->wrapWithPlugins($originalId, $id, $instance);
    }

    /**
     * @throws PluginException|ReflectionException
     */
    private function wrapWithPlugins(
        string $originalId,
        string $id,
        object $instance,
    ): object {
        if ($this->pluginInterceptor === null) {
            return $instance;
        }

        return $this->pluginInterceptor->createProxy($originalId, $id, $instance);
    }

    /**
     * Build a new instance, following Preferences and bindings. Never reads or stores a shared instance.
     *
     * @param array<string, mixed>|null $runtimeArguments Values of a make(), also an empty array. Null for a get().
     * @throws ArgumentException|BindingException|CircularDependencyException|ReflectionException|PluginException|PreferenceConflictException
     */
    private function build(
        string $id,
        #[SensitiveParameter] ?array $runtimeArguments = null,
    ): object {
        $forMake = $runtimeArguments !== null;
        $originalId = $id;

        // Check if there's a preference for this class (class → class replacement)
        if ($this->preferenceRegistry !== null) {
            $preference = $this->preferenceRegistry->getPreference($id);
            if ($preference !== null) {
                $id = $preference;
            }
        }

        // Check if there's a binding for this interface
        if (isset($this->bindings[$id])) {
            $binding = $this->bindings[$id];

            // Closure bindings are called with the container
            if ($binding instanceof Closure) {
                return $this->resolveClosureBinding($originalId, $id, $binding, $forMake);
            }

            $id = $binding;

            // The bound class may itself be replaced. Only a Closure binding of the replacement
            // is used: a class binding is never followed again (it could point back at the original).
            $replacement = $this->preferenceRegistry?->getPreference($id);

            if ($replacement !== null) {
                $id = $replacement;

                $replacementBinding = $this->bindings[$id] ?? null;

                if ($replacementBinding instanceof Closure) {
                    return $this->resolveClosureBinding($originalId, $id, $replacementBinding, $forMake);
                }
            }
        }

        if (
            interface_exists($id)
            && !class_exists($id)
        ) {
            if (str_starts_with($id, 'Marko\\')) {
                $parts = explode('\\', $id);
                $segment = $parts[1] ?? '';
                $noDriverClass = "Marko\\$segment\\Exceptions\\NoDriverException";

                if (
                    $segment !== ''
                    && class_exists($noDriverClass)
                    && method_exists($noDriverClass, 'noDriverInstalled')
                ) {
                    // Pass the unresolved interface to factories that accept it, so the
                    // exception can tell a missing driver apart from a missing binding.
                    $acceptsInterface = new ReflectionMethod($noDriverClass, 'noDriverInstalled')
                        ->getNumberOfParameters() > 0;

                    throw $acceptsInterface
                        ? $noDriverClass::noDriverInstalled($id)
                        : $noDriverClass::noDriverInstalled();
                }
            }

            throw BindingException::noImplementation($id);
        }

        if (isset($this->resolving[$id])) {
            throw CircularDependencyException::forChain([...array_keys($this->resolving), $id]);
        }

        $requiredBy = array_key_last($this->resolving);

        if (!class_exists($id)) {
            throw BindingException::classNotFound(
                class: $id,
                requiredBy: $requiredBy !== null ? (string) $requiredBy : null,
            );
        }

        $reflectionClass = new ReflectionClass($id);

        if ($reflectionClass->isEnum()) {
            throw BindingException::enumCannotBeBuilt(
                enum: $id,
                requiredBy: $requiredBy !== null ? (string) $requiredBy : null,
            );
        }

        $builder = $this->buildingAttribute($reflectionClass);

        if ($builder !== null) {
            return $this->buildThroughAttribute($originalId, $id, $builder, $runtimeArguments);
        }

        $constructor = $reflectionClass->getConstructor();

        if (
            $runtimeArguments !== null
            && $runtimeArguments !== []
        ) {
            $this->argumentResolver->validate($reflectionClass, $runtimeArguments, acceptObjects: true);
        }

        if ($constructor === null) {
            if ($this->effectiveArguments($id) !== []) {
                $this->validateClassArguments($reflectionClass);
            }

            $instance = new $id();
        } else {
            $this->resolving[$id] = true;

            try {
                $parameters = $constructor->getParameters();
                $dependencies = [];
                $arguments = $this->effectiveArguments($id);

                if ($arguments !== []) {
                    $this->validateClassArguments($reflectionClass);
                }

                foreach ($parameters as $parameter) {
                    if (
                        $runtimeArguments !== null
                        && array_key_exists($parameter->getName(), $runtimeArguments)
                    ) {
                        $dependencies[] = $this->argumentResolver->resolveValue(
                            $parameter,
                            $runtimeArguments[$parameter->getName()],
                            $id,
                            $this,
                            true,
                        );
                        continue;
                    }

                    if (array_key_exists($parameter->getName(), $arguments)) {
                        $dependencies[] = $this->argumentResolver->resolveValue(
                            $parameter,
                            $arguments[$parameter->getName()],
                            $id,
                            $this,
                        );
                        continue;
                    }

                    $type = $parameter->getType();

                    // Use default value for builtin types or untyped parameters
                    if (
                        !$type instanceof ReflectionNamedType
                        || $type->isBuiltin()
                    ) {
                        if ($parameter->isDefaultValueAvailable()) {
                            $dependencies[] = $parameter->getDefaultValue();
                            continue;
                        }
                        throw BindingException::unresolvableParameter(parameter: $parameter->getName(), class: $id);
                    }

                    $typeName = $type->getName();

                    // Closure cannot be instantiated - use default value if available
                    if (
                        $typeName === 'Closure'
                        || $typeName === Closure::class
                    ) {
                        if ($parameter->isDefaultValueAvailable()) {
                            $dependencies[] = $parameter->getDefaultValue();
                            continue;
                        }
                        throw BindingException::unresolvableParameter(parameter: $parameter->getName(), class: $id);
                    }

                    // An enum or a class built through named constructors can never be autowired - use the default
                    if (
                        $parameter->isDefaultValueAvailable()
                        && $this->cannotBeAutowired($typeName)
                    ) {
                        $dependencies[] = $parameter->getDefaultValue();
                        continue;
                    }

                    $dependencies[] = $this->resolve($typeName);
                }

                if ($reflectionClass->isInstantiable()) {
                    // No reflection call, whose frame would hold every value in a stack trace
                    $instance = new $id(...$dependencies);
                } else {
                    // Fails with the reflection error, without passing the values
                    $instance = $reflectionClass->newInstanceArgs();
                }
            } finally {
                unset($this->resolving[$id]);
            }
        }

        return $this->wrapWithPlugins($originalId, $id, $instance);
    }
}
