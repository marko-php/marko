<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Marko\Core\Container\ContainerInterface;
use Marko\Core\Exceptions\PluginException;
use ReflectionClass;
use ReflectionException;

readonly class PluginInterceptor
{
    public function __construct(
        private ContainerInterface $container,
        private PluginRegistry $registry,
        private InterceptorClassGenerator $generator,
    ) {}

    /**
     * Create a proxy for a target that intercepts method calls via plugins.
     *
     * Returns the original $target unchanged when no plugins are applicable, or when it already
     * runs all of them.
     *
     * @param string $originalId  The interface or class originally requested
     *                            (e.g. HasherInterface::class).
     * @param string $resolvedId  The concrete class after container resolution
     *                            (e.g. BcryptHasher::class).
     * @param object $target      The already-constructed instance to wrap.
     * @return object             Either $target unchanged or a generated interceptor.
     * @throws PluginException|ReflectionException
     */
    public function createProxy(
        string $originalId,
        string $resolvedId,
        object $target,
    ): object {
        // The object that holds the state. A wrapper is followed to its target. A subclass interceptor
        // holds the state itself: its getPluginTarget() is the object it was copied from, which is outdated
        $object = $target;
        $boundClasses = [$resolvedId];

        while ($object instanceof AbstractInterfaceInterceptor) {
            array_push($boundClasses, ...$this->classTargets($object));
            $object = $object->getPluginTarget();
        }

        $isSubclass = in_array(PluginInterception::class, class_uses($object), true);
        $realClass = $object::class;

        if ($isSubclass) {
            array_push($boundClasses, ...$this->classTargets($object));
            $realClass = get_parent_class($object);
        }

        // The classes a returned interceptor runs plugins of count as bound classes, so none gets lost
        $targets = $this->registry->getPluginTargets($realClass, $boundClasses);

        if ($targets === []) {
            return $target;
        }

        if (
            $target instanceof PluginInterceptedInterface
            && array_diff($targets, $target->getPluginTargetClasses()) === []
        ) {
            return $target;
        }

        // A class with plugins is always handed out as a subclass: a wrapper is not an instance of it
        $classWithPlugins = array_find(
            $targets,
            fn (string $name): bool => class_exists($name)
                && $this->registry->hasPluginsFor($name),
        );

        // A subclass interceptor can only be replaced: a wrapper around it would run its plugins twice
        if (
            $classWithPlugins !== null
            || $isSubclass
        ) {
            // There is no wrapper for the plugins of a class: only a subclass can run them. For the
            // bound class itself, the generator says what stops it
            if (
                $realClass !== $resolvedId
                && !$this->generator->canExtend($realClass, $targets, $this->registry)
            ) {
                throw PluginException::cannotInterceptReturnedObject(
                    concreteClass: $realClass,
                    requestedId: $originalId,
                    pluginTarget: $classWithPlugins ?? $targets[0],
                );
            }

            return $this->createSubclass(
                $realClass,
                $targets,
                $object,
                $isSubclass ? $object->getPluginTarget() : $object,
            );
        }

        if (
            interface_exists($originalId)
            && in_array($originalId, $targets, true)
        ) {
            return $this->createWrapper(
                $this->generateWrapper($originalId, $object, $targets),
                $object,
                $targets,
            );
        }

        return $this->wrapForInterface(
            $originalId,
            $resolvedId,
            $this->interfaceToWrap($targets),
            $object,
            $targets,
        );
    }

    /**
     * The classes among the targets of an interceptor.
     *
     * @return list<class-string>
     */
    private function classTargets(
        object $interceptor,
    ): array {
        /** @var PluginInterceptedInterface $interceptor */
        return array_values(array_filter($interceptor->getPluginTargetClasses(), class_exists(?)));
    }

    /**
     * The first target interface a wrapper can be built for. When there is none, the first target
     * interface, so that building its wrapper says why.
     *
     * @param non-empty-list<class-string> $targets Interfaces come first. A class among them is
     *     there for its order list only, and is never wrapped
     * @return class-string
     * @throws ReflectionException
     */
    private function interfaceToWrap(
        array $targets,
    ): string {
        $interfaces = array_values(array_filter($targets, interface_exists(?)));

        return array_find($interfaces, $this->generator->canWrap(?)) ?? $interfaces[0];
    }

    /**
     * Wrap $target for the plugged $interface, or hand out a subclass of its own class when the
     * wrapper is not what was requested.
     *
     * @param class-string $interface
     * @param list<class-string> $targets
     * @throws PluginException|ReflectionException
     */
    private function wrapForInterface(
        string $originalId,
        string $resolvedId,
        string $interface,
        object $target,
        array $targets,
    ): object {
        $className = $this->generateWrapper($interface, $target, $targets);

        // A wrapper that is not what was requested cannot be injected where the class is
        // asked for by name: hand out a subclass of the object's own class instead.
        if (
            !is_a($className, $originalId, true)
            && $target instanceof $originalId
        ) {
            if ($this->generator->canExtend($target::class, $targets, $this->registry)) {
                return $this->createSubclass($target::class, $targets, $target, $target);
            }

            // An interface that the wrapper cannot implement, on a class that cannot be extended
            // instead: the wrapper would be handed to code that asks for it and fail there.
            if (
                interface_exists($originalId)
                && new ReflectionClass($target)->isFinal()
            ) {
                throw PluginException::finalClassLosesInterface(
                    concreteClass: $target::class,
                    requestedInterface: $originalId,
                    pluggedInterface: $interface,
                );
            }

            // The plugins came with the returned object, not with the name it is bound under
            if (!$this->hasPlugins($originalId, $resolvedId)) {
                throw PluginException::cannotInterceptReturnedObject(
                    concreteClass: $target::class,
                    requestedId: $originalId,
                    pluginTarget: $interface,
                );
            }
        }

        return $this->createWrapper($className, $target, $targets);
    }

    /**
     * Whether the names an object is asked for and bound under have plugins of their own.
     */
    private function hasPlugins(
        string $originalId,
        string $resolvedId,
    ): bool {
        if ($this->registry->hasPluginsFor($originalId)) {
            return true;
        }

        // A closure binding can be put under a name that is no class or interface, such as 'prices'
        if (
            !class_exists($resolvedId)
            && !interface_exists($resolvedId)
        ) {
            return false;
        }

        return $this->registry->getPluginTargets($resolvedId) !== [];
    }

    /**
     * @param class-string $interface
     * @param list<class-string> $targets
     * @throws PluginException|ReflectionException
     */
    private function generateWrapper(
        string $interface,
        object $target,
        array $targets,
    ): string {
        return $this->generator->generateInterfaceWrapper($interface, $this->registry, $target::class, $targets);
    }

    /**
     * @param list<class-string> $targets
     */
    private function createWrapper(
        string $className,
        object $target,
        array $targets,
    ): object {
        /** @var PluginInterceptedInterface&object $instance */
        $instance = new $className();
        $instance->initInterception($target, $targets, $this->container, $this->registry);

        return $instance;
    }

    /**
     * Build a subclass of $classToExtend that holds a copy of $source's state, with the plugins
     * of the targets.
     *
     * @param class-string $classToExtend The class of $source, or its parent when $source is a
     *     subclass interceptor, whose own properties are not copied
     * @param list<class-string> $targets
     * @param object $pluginTarget What getPluginTarget() returns
     * @throws PluginException|ReflectionException
     */
    private function createSubclass(
        string $classToExtend,
        array $targets,
        object $source,
        object $pluginTarget,
    ): object {
        $className = $this->generator->generateConcreteSubclass(
            $classToExtend,
            $this->registry,
            $targets,
        );

        /** @var PluginInterceptedInterface&object $instance */
        $instance = (new ReflectionClass($className))->newInstanceWithoutConstructor();
        $this->copyProperties($source, $instance, $classToExtend);
        $instance->initInterception($pluginTarget, $targets, $this->container, $this->registry);

        return $instance;
    }

    /**
     * Copy all property values from $source onto $destination by walking the
     * class hierarchy of $source, from $from upwards. Only properties declared in
     * each class are processed at that level, and a parent's property that a class
     * below it declared again is the same property and is copied once.
     * Private/protected properties are accessible via reflection in PHP 8.1+.
     *
     * @param class-string $from
     * @throws ReflectionException
     */
    private function copyProperties(
        object $source,
        object $destination,
        string $from,
    ): void {
        $class = new ReflectionClass($from);
        $declaredBelow = [];

        while ($class !== false) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic()) {
                    continue;
                }

                if ($property->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }

                if (!$property->isPrivate()) {
                    if (isset($declaredBelow[$property->getName()])) {
                        continue;
                    }

                    $declaredBelow[$property->getName()] = true;
                }

                if ($property->isVirtual()) {
                    continue;
                }

                if (!$property->isInitialized($source)) {
                    continue;
                }

                if ($property->hasHooks()) {
                    $property->setRawValue($destination, $property->getRawValue($source));

                    continue;
                }

                $property->setValue($destination, $property->getValue($source));
            }

            $class = $class->getParentClass();
        }
    }
}
