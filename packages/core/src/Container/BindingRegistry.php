<?php

declare(strict_types=1);

namespace Marko\Core\Container;

use Closure;
use Marko\Core\Exceptions\ArgumentConflictException;
use Marko\Core\Exceptions\BindingConflictException;
use Marko\Core\Module\ModuleManifest;

class BindingRegistry
{
    public const array SOURCE_PRIORITY = [
        'vendor' => 0,
        'modules' => 1,
        'app' => 2,
    ];

    /**
     * @var array<string, array{module: string, source: string}>
     */
    private array $bindings = [];

    /**
     * @var array<string, array{module: string, source: string}>
     */
    private array $fallbacks = [];

    private readonly ArgumentRegistry $arguments;

    public function __construct(
        private readonly Container $container,
    ) {
        $this->arguments = new ArgumentRegistry($container);
    }

    /**
     * @throws BindingConflictException|ArgumentConflictException When same-priority modules bind the same interface or set the same argument
     */
    public function registerModule(
        ModuleManifest $module,
    ): void {
        $this->arguments->registerModule($module);

        foreach ($module->bindings as $interface => $implementation) {
            $this->registerBinding($interface, $implementation, $module);
        }

        foreach ($module->singletons as $interface => $implementation) {
            if (is_int($interface)) {
                // List-style: just mark as singleton, binding comes from 'bindings' or autowiring
                $this->container->singleton($implementation);
                continue;
            }
            $this->registerBinding($interface, $implementation, $module);
            $this->container->singleton($interface);
        }
    }

    /**
     * Call it once registerModule() has run for every module.
     *
     * @throws BindingConflictException When same-priority modules declare a fallback for the same interface
     */
    public function registerFallbacks(
        ModuleManifest $module,
    ): void {
        foreach ($module->fallbacks as $interface => $implementation) {
            if (isset($this->bindings[$interface])) {
                continue;
            }

            $existing = $this->fallbacks[$interface] ?? null;

            if ($existing !== null) {
                $tierComparison = $this->compareTier($module, $existing);

                if ($tierComparison === 0) {
                    throw BindingConflictException::multipleFallbacks(
                        interface: $interface,
                        modules: [$existing['module'], $module->name],
                    );
                }

                if ($tierComparison < 0) {
                    continue;
                }
            }

            $this->fallbacks[$interface] = [
                'module' => $module->name,
                'source' => $module->source,
            ];

            $this->container->bind($interface, $implementation);
            $this->applyArguments($interface, $implementation, $module);
        }
    }

    /**
     * @param array{module: string, source: string} $registered
     * @return int Negative when the module's tier is below the registered one, 0 when equal, positive when above
     */
    private function compareTier(
        ModuleManifest $module,
        array $registered,
    ): int {
        return (self::SOURCE_PRIORITY[$module->source] ?? 0) <=> (self::SOURCE_PRIORITY[$registered['source']] ?? 0);
    }

    /**
     * @throws BindingConflictException
     */
    private function registerBinding(
        string $interface,
        string|Closure $implementation,
        ModuleManifest $module,
    ): void {
        if (isset($this->bindings[$interface])) {
            $existingBinding = $this->bindings[$interface];
            $tierComparison = $this->compareTier($module, $existingBinding);

            // Same priority = conflict
            if ($tierComparison === 0) {
                throw BindingConflictException::multipleBindings(
                    interface: $interface,
                    modules: [$existingBinding['module'], $module->name],
                );
            }

            // Lower priority cannot override higher priority
            if ($tierComparison < 0) {
                return;
            }
        }

        $this->bindings[$interface] = [
            'module' => $module->name,
            'source' => $module->source,
        ];

        $this->container->bind($interface, $implementation);
        $this->applyArguments($interface, $implementation, $module);
    }

    private function applyArguments(
        string $interface,
        string|Closure $implementation,
        ModuleManifest $module,
    ): void {
        if ($implementation instanceof Closure) {
            $this->arguments->dropOutranked($interface, self::SOURCE_PRIORITY[$module->source] ?? 0);
        } else {
            $this->arguments->bindingReplaced($interface);
        }
    }
}
