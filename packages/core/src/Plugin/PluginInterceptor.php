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
     * Returns the original $target unchanged when no plugins are applicable.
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
        $this->assertNoAmbiguousObject($originalId, $resolvedId, $target);

        // --- 1. Determine whether any plugins apply --------------------------

        $originalSameAsResolved = $originalId === $resolvedId;

        if ($originalSameAsResolved) {
            if (!$this->registry->hasPluginsForClassOrInterfaces($resolvedId)) {
                return $this->interceptReturnedObject($originalId, $resolvedId, $target);
            }
        } else {
            $hasOriginal = $this->registry->hasPluginsFor($originalId);
            $hasResolved = $this->registry->hasPluginsForClassOrInterfaces($resolvedId);

            if (
                !$hasOriginal
                && !$hasResolved
            ) {
                return $this->interceptReturnedObject($originalId, $resolvedId, $target);
            }
        }

        // --- 2. Leave an interceptor for the same plugins alone --------------

        $originalIsPlugged = interface_exists($originalId)
            && $this->registry->hasPluginsFor($originalId);
        $pluginKey = $originalIsPlugged
            ? $originalId
            : ($this->registry->getEffectiveTargetClass($resolvedId) ?? $resolvedId);

        if (
            $target instanceof PluginInterceptedInterface
            && $target->getPluginTargetClass() === $pluginKey
            && $target instanceof $originalId
        ) {
            return $target;
        }

        // --- 3. Choose strategy and generate interceptor class ---------------

        // Interface wrapper: $originalId is an interface with plugins.
        if ($originalIsPlugged) {
            $this->assertNoOtherPluggedInterface($originalId, $target);

            $className = $this->generator->generateInterfaceWrapper(
                $originalId,
                $this->registry,
                $target::class,
            );

            /** @var PluginInterceptedInterface&object $instance */
            $instance = new $className();
            $instance->initInterception($target, $originalId, $this->container, $this->registry);

            return $instance;
        }

        // Fall back: check the concrete class and its interfaces.
        $effectiveTarget = $this->registry->getEffectiveTargetClass($resolvedId);

        if (
            $effectiveTarget !== null
            && interface_exists($effectiveTarget)
        ) {
            // Effective target is an interface → interface wrapper strategy.
            return $this->wrapForInterface($originalId, $effectiveTarget, $target);
        }

        // Concrete subclass strategy.
        return $this->createSubclass($resolvedId, $resolvedId, $target);
    }

    /**
     * Run the plugins of the object itself when a closure binding returned an object of another
     * class than the name it is bound under, and that name has no plugins.
     *
     * @throws PluginException|ReflectionException
     */
    private function interceptReturnedObject(
        string $originalId,
        string $resolvedId,
        object $target,
    ): object {
        $real = $target;

        while ($real instanceof PluginInterceptedInterface) {
            // Its plugins are chosen already, and none may run twice
            if ($this->registry->hasPluginsFor($real->getPluginTargetClass())) {
                return $target;
            }

            $real = $real->getPluginTarget();
        }

        // The normal autowired case: its plugins were looked up for this very class already
        if ($real::class === $resolvedId) {
            return $target;
        }

        $effectiveTarget = $this->registry->getEffectiveTargetClass($real::class);

        if ($effectiveTarget === null) {
            return $target;
        }

        if (!interface_exists($effectiveTarget)) {
            // There is no wrapper for the plugins of a class: only a subclass can run them
            if (!$this->generator->canExtend($target::class, $effectiveTarget, $this->registry)) {
                throw PluginException::cannotInterceptReturnedObject($target::class, $originalId, $effectiveTarget);
            }

            return $this->createSubclass($target::class, $effectiveTarget, $target);
        }

        return $this->wrapForInterface($originalId, $effectiveTarget, $target, true);
    }

    /**
     * Wrap $target for the plugged $effectiveTarget interface, or hand out a subclass of its own
     * class when the wrapper is not what was requested.
     *
     * @param class-string $effectiveTarget
     * @param bool $refuseUnusableWrapper Throw instead of returning a wrapper that is not what
     *     was requested, when $target was usable as that and cannot be extended instead
     * @throws PluginException|ReflectionException
     */
    private function wrapForInterface(
        string $originalId,
        string $effectiveTarget,
        object $target,
        bool $refuseUnusableWrapper = false,
    ): object {
        $className = $this->generator->generateInterfaceWrapper(
            $effectiveTarget,
            $this->registry,
            $target::class,
        );

        // A wrapper that is not what was requested cannot be injected where the class is
        // asked for by name: hand out a subclass of the object's own class instead.
        if (
            !is_a($className, $originalId, true)
            && $target instanceof $originalId
        ) {
            if ($this->generator->canExtend($target::class, $effectiveTarget, $this->registry)) {
                return $this->createSubclass($target::class, $effectiveTarget, $target);
            }

            // An interface that the wrapper cannot implement, on a class that cannot be extended
            // instead: the wrapper would be handed to code that asks for it and fail there.
            if (
                interface_exists($originalId)
                && new ReflectionClass($target)->isFinal()
            ) {
                throw PluginException::finalClassLosesInterface($target::class, $originalId, $effectiveTarget);
            }

            if ($refuseUnusableWrapper) {
                throw PluginException::cannotInterceptReturnedObject($target::class, $originalId, $effectiveTarget);
            }
        }

        /** @var PluginInterceptedInterface&object $instance */
        $instance = new $className();
        $instance->initInterception($target, $effectiveTarget, $this->container, $this->registry);

        return $instance;
    }

    /**
     * Refuse an object that a closure binding returns under a name that is not its class, when
     * its class implements two interfaces with plugins: no plugins would run, or only some. The
     * object then gets no interceptor, so the plugins of its interfaces could not all run.
     *
     * The object is the real one: an interceptor is followed to its target. An interceptor that
     * has its plugins on a class already runs the plugins of that class, so the object behind it
     * is not ambiguous.
     *
     * @throws PluginException
     */
    private function assertNoAmbiguousObject(
        string $originalId,
        string $resolvedId,
        object $target,
    ): void {
        if (
            (
                interface_exists($originalId)
                && $this->registry->hasPluginsFor($originalId)
            )
            || $this->registry->hasPluginsFor($resolvedId)
        ) {
            return;
        }

        while ($target instanceof PluginInterceptedInterface) {
            if (class_exists($target->getPluginTargetClass())) {
                return;
            }

            $target = $target->getPluginTarget();
        }

        if ($target::class !== $resolvedId) {
            $this->registry->getEffectiveTargetClass($target::class);
        }
    }

    /**
     * Refuse a wrapper for $pluggedInterface when the object behind it implements another
     * interface that has plugins: the wrapper would leave that interface out, and its plugins
     * would not run. The object is the real one: an interceptor is followed to its target.
     *
     * @param class-string $pluggedInterface
     * @throws PluginException
     */
    private function assertNoOtherPluggedInterface(
        string $pluggedInterface,
        object $target,
    ): void {
        while ($target instanceof PluginInterceptedInterface) {
            $target = $target->getPluginTarget();
        }

        $interfaces = array_values(array_unique([
            $pluggedInterface,
            ...$this->registry->getPluggedInterfaces($target::class),
        ]));

        if (count($interfaces) > 1) {
            sort($interfaces);

            throw PluginException::ambiguousInterfacePlugins($target::class, $interfaces);
        }
    }

    /**
     * Build a subclass of $classToExtend that holds a copy of $target's state, with the plugins
     * registered under $pluginTarget.
     *
     * @param class-string $classToExtend
     * @param class-string $pluginTarget
     * @throws PluginException|ReflectionException
     */
    private function createSubclass(
        string $classToExtend,
        string $pluginTarget,
        object $target,
    ): object {
        $className = $this->generator->generateConcreteSubclass(
            $classToExtend,
            $this->registry,
            $pluginTarget,
        );

        /** @var PluginInterceptedInterface&object $instance */
        $instance = (new ReflectionClass($className))->newInstanceWithoutConstructor();
        $this->copyProperties($target, $instance);
        $instance->initInterception($target, $pluginTarget, $this->container, $this->registry);

        return $instance;
    }

    /**
     * Copy all property values from $source onto $destination by walking the
     * class hierarchy of $source. Only properties declared in each class are
     * processed at that level, and a parent's property that a class below it
     * declared again is the same property and is copied once.
     * Private/protected properties are accessible via reflection in PHP 8.1+.
     */
    private function copyProperties(
        object $source,
        object $destination,
    ): void {
        $class = new ReflectionClass($source);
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
