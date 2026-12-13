<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Closure;
use Marko\Core\Container\ContainerInterface;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;
use ReflectionMethod;

/**
 * Trait that implements the core before→target→after plugin chain logic.
 *
 * This trait is a deliberate exception to the "No Traits" code standard.
 * It exists because generated interceptor classes (both interface wrappers and
 * concrete subclasses) must share this logic, and a trait is the only viable
 * mechanism for sharing logic with eval-generated classes while keeping generated
 * code minimal.
 *
 * @codingStandardsIgnoreFile
 */
trait PluginInterception
{
    private readonly object $pluginTarget;

    /** @var class-string */
    private readonly string $pluginTargetClass;

    private readonly ContainerInterface $pluginContainer;

    private readonly PluginRegistry $pluginRegistry;

    /**
     * Initialize the interception state. Called after object construction by
     * the interceptor factory.
     *
     * @param class-string $pluginTargetClass
     */
    public function initInterception(
        object $pluginTarget,
        string $pluginTargetClass,
        ContainerInterface $pluginContainer,
        PluginRegistry $pluginRegistry,
    ): void {
        $this->pluginTarget = $pluginTarget;
        $this->pluginTargetClass = $pluginTargetClass;
        $this->pluginContainer = $pluginContainer;
        $this->pluginRegistry = $pluginRegistry;
    }

    /**
     * Get the underlying target instance.
     */
    public function getPluginTarget(): object
    {
        return $this->pluginTarget;
    }

    /**
     * Get the class or interface the plugins of this interceptor are registered under.
     *
     * @return class-string
     */
    public function getPluginTargetClass(): string
    {
        return $this->pluginTargetClass;
    }

    /**
     * Execute the plugin chain for a method call using the wrapper strategy.
     * Calls $this->pluginTarget->$method(...$arguments) as the target invocation.
     * When the method returns `static`, the result is turned into an interceptor first.
     *
     * @param array<mixed> $arguments
     * @throws PluginArgumentCountException|ContainerExceptionInterface|ReflectionException
     */
    protected function interceptCall(
        string $method,
        array $arguments,
        bool $returnsStatic = false,
    ): mixed {
        $arguments = $this->runBeforePlugins($method, $arguments, $shortCircuit);

        if ($shortCircuit !== null) {
            return $shortCircuit;
        }

        $result = $this->pluginTarget->$method(...$arguments);

        if ($returnsStatic) {
            $result = $this->keepInterceptor($result);
        }

        return $this->runAfterPlugins($method, $arguments, $result);
    }

    /**
     * Execute the plugin chain for a method call using the subclass strategy.
     * Calls $parentCall(...$arguments) as the target invocation.
     *
     * @param array<mixed> $arguments
     * @throws PluginArgumentCountException|ContainerExceptionInterface|ReflectionException
     */
    protected function interceptParentCall(
        string $method,
        array $arguments,
        Closure $parentCall,
    ): mixed {
        $arguments = $this->runBeforePlugins($method, $arguments, $shortCircuit);

        if ($shortCircuit !== null) {
            return $shortCircuit;
        }

        $result = $parentCall(...$arguments);

        return $this->runAfterPlugins($method, $arguments, $result);
    }

    /**
     * Turn what a `static`-returning method of the target returned into an interceptor.
     * The target itself becomes this interceptor, a copy of the target gets an interceptor
     * of its own, and anything else (null, a scalar, an interceptor of this generated class)
     * is returned as it is. An interceptor of another generated class is wrapped like a copy.
     */
    protected function keepInterceptor(
        mixed $result,
    ): mixed {
        if ($result === $this->pluginTarget) {
            return $this;
        }

        if ($result instanceof static) {
            return $result;
        }

        if ($result instanceof $this->pluginTargetClass) {
            return clone($this, ['pluginTarget' => $result]);
        }

        return $result;
    }

    /**
     * Run before plugins and return (potentially modified) arguments.
     * Sets $shortCircuit to the early return value when a before plugin short-circuits.
     *
     * @param array<mixed> $arguments
     * @return array<mixed>
     * @throws PluginArgumentCountException|ContainerExceptionInterface|ReflectionException
     */
    private function runBeforePlugins(
        string $method,
        array $arguments,
        mixed &$shortCircuit,
    ): array {
        $shortCircuit = null;
        $beforeMethods = $this->pluginRegistry->getBeforeMethodsFor($this->pluginTargetClass, $method);

        foreach ($beforeMethods as $beforeMethod) {
            $plugin = $this->pluginContainer->get($beforeMethod['pluginClass']);
            $result = $beforeMethod['subject']
                ? $plugin->{$beforeMethod['method']}($this, ...$arguments)
                : $plugin->{$beforeMethod['method']}(...$arguments);

            if (is_array($result)) {
                $expectedCount = (new ReflectionMethod($this->pluginTarget, $method))->getNumberOfParameters();
                if (count($result) !== $expectedCount) {
                    throw PluginArgumentCountException::wrongCount(
                        pluginClass: $beforeMethod['pluginClass'],
                        targetClass: $this->pluginTargetClass,
                        targetMethod: $method,
                        expectedCount: $expectedCount,
                        actualCount: count($result),
                    );
                }
                $arguments = $result;
            } elseif ($result !== null) {
                $shortCircuit = $result;

                return $arguments;
            }
        }

        return $arguments;
    }

    /**
     * Run after plugins and return the final result.
     *
     * @param array<mixed> $arguments
     * @throws ContainerExceptionInterface
     */
    private function runAfterPlugins(
        string $method,
        array $arguments,
        mixed $result,
    ): mixed {
        $afterMethods = $this->pluginRegistry->getAfterMethodsFor($this->pluginTargetClass, $method);

        foreach ($afterMethods as $afterMethod) {
            $plugin = $this->pluginContainer->get($afterMethod['pluginClass']);
            $result = $afterMethod['subject']
                ? $plugin->{$afterMethod['method']}($this, $result, ...$arguments)
                : $plugin->{$afterMethod['method']}($result, ...$arguments);
        }

        return $result;
    }
}
