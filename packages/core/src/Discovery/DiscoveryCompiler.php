<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

use Error;
use Marko\Core\Command\CommandDefinition;
use Marko\Core\Command\CommandDiscovery;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\PreferenceDiscovery;
use Marko\Core\Container\PreferenceRecord;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Event\ObserverDefinition;
use Marko\Core\Event\ObserverDiscovery;
use Marko\Core\Exceptions\CommandException;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\EventException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Module\GlobalMiddlewareResolver;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Module\ModulePriority;
use Marko\Core\Plugin\PluginArrangement;
use Marko\Core\Plugin\PluginArranger;
use Marko\Core\Plugin\PluginDefinition;
use Marko\Core\Plugin\PluginDiscovery;
use Marko\Core\Plugin\PluginRegistry;
use Marko\Routing\Middleware\MiddlewareInterface;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;

/**
 * Runs every discovery pass over a resolved module list and returns the
 * payload that DiscoveryCache::write() consumes: the module list itself,
 * preferences, plugins, observers, commands, the global middleware order,
 * and one section per DiscoveryCacheContributorInterface declared by a
 * module's module.php 'discovery' key.
 *
 * The four core attribute passes construct their discovery classes directly
 * with `new` (no #[Preference] targets them, and discovery runs before
 * preferences apply). Contributors are resolved through the container so a
 * package's contributor can inject what it needs.
 */
readonly class DiscoveryCompiler
{
    public function __construct(
        private ContainerInterface $container,
    ) {}

    /**
     * Compile a cache payload by running every discovery pass over the given modules.
     *
     * @param array<ModuleManifest> $modules Enabled modules in load order
     * @return array{version: int, modules: array<ModuleManifest>, preferences: PreferenceRecord[], plugins: PluginDefinition[], observers: ObserverDefinition[], commands: CommandDefinition[], globalMiddleware: array<int, string>, sections: array<string, array<mixed>>, pluginArrangement: PluginArrangement}
     *
     * @throws Error|CommandException|DiscoveryCacheException|EventException|ModuleException|PluginException|PreferenceConflictException|ContainerExceptionInterface|ReflectionException
     */
    public function compile(
        array $modules,
    ): array {
        // The record outlives a boot, and the cache is never compiled from its lists
        VendorAttributeFiles::clear();

        $preferenceRegistry = new PreferenceRegistry();
        $preferences = $this->runPreferenceDiscovery($modules, $preferenceRegistry);
        $pluginArrangement = $this->runPluginDiscovery($modules, $preferenceRegistry);

        return [
            'version' => DiscoveryCache::CACHE_VERSION,
            'modules' => array_values($modules),
            'preferences' => $preferences,
            'plugins' => $pluginArrangement->definitions,
            'pluginArrangement' => $pluginArrangement,
            'observers' => $this->runObserverDiscovery($modules),
            'commands' => $this->runCommandDiscovery($modules),
            'globalMiddleware' => $this->resolveGlobalMiddleware($modules),
            'sections' => $this->runContributors($modules),
        ];
    }

    /**
     * Only the winning Preference of each replaced class is compiled, so a cached boot picks the
     * same one as a live boot. Every record still goes through a registry, which rejects a
     * conflict between modules of the same priority.
     *
     * @param array<ModuleManifest> $modules
     * @return PreferenceRecord[]
     *
     * @throws Error|ModuleException|PreferenceConflictException
     */
    private function runPreferenceDiscovery(
        array $modules,
        PreferenceRegistry $registry,
    ): array {
        $discovery = new PreferenceDiscovery();
        $winners = [];

        foreach (new ModulePriority()->highestFirst($modules) as $module) {
            foreach ($discovery->discoverInModule($module) as $record) {
                $registry->register($record->replaces, $record->replacement, $module->name, $module->source);
                $winners[$record->replaces] ??= $record;
            }
        }

        return array_values($winners);
    }

    /**
     * Arranged as on a live boot, so the cache holds the active definitions and their order. Every active
     * definition still goes through a registry, which rejects a plugin that a boot would refuse.
     *
     * @param array<ModuleManifest> $modules
     *
     * @throws Error|ModuleException|PluginException|PreferenceConflictException|ReflectionException
     */
    private function runPluginDiscovery(
        array $modules,
        PreferenceRegistry $preferenceRegistry,
    ): PluginArrangement {
        $discovery = new PluginDiscovery();
        $definitionsByModule = [];

        foreach ($modules as $module) {
            $definitionsByModule[$module->name] = $discovery->discoverInModule($module);
        }

        $arrangement = new PluginArranger()->arrange($modules, $definitionsByModule, $preferenceRegistry);
        $registry = new PluginRegistry();

        foreach ($arrangement->definitions as $definition) {
            $registry->register($definition);
        }

        return $arrangement;
    }

    /**
     * @param array<ModuleManifest> $modules
     * @return ObserverDefinition[]
     *
     * @throws EventException|ModuleException
     */
    private function runObserverDiscovery(
        array $modules,
    ): array {
        $discovery = new ObserverDiscovery(new ClassFileParser());

        return $discovery->discover($modules);
    }

    /**
     * @param array<ModuleManifest> $modules
     * @return CommandDefinition[]
     *
     * @throws CommandException|ModuleException
     */
    private function runCommandDiscovery(
        array $modules,
    ): array {
        $discovery = new CommandDiscovery(new ClassFileParser());

        return $discovery->discover($modules);
    }

    /**
     * Global middleware only exists when marko/routing is installed, matching
     * the live boot path in Application.
     *
     * @param array<ModuleManifest> $modules
     * @return array<int, string>
     *
     * @throws ModuleException
     */
    private function resolveGlobalMiddleware(
        array $modules,
    ): array {
        if (!interface_exists(MiddlewareInterface::class)) {
            return [];
        }

        return new GlobalMiddlewareResolver()->resolve($modules);
    }

    /**
     * @param array<ModuleManifest> $modules
     * @return array<string, array<mixed>>
     *
     * @throws DiscoveryCacheException|ContainerExceptionInterface
     */
    private function runContributors(
        array $modules,
    ): array {
        $sections = [];

        /** @var array<string, string> $owners section key => contributor class */
        $owners = [];

        foreach ($modules as $module) {
            foreach ($module->discovery as $className) {
                $contributor = $this->resolveContributor($module, $className);
                $key = $contributor->key();

                if (isset($owners[$key])) {
                    throw DiscoveryCacheException::duplicateContributorKey(
                        key: $key,
                        firstClass: $owners[$key],
                        secondClass: $className,
                    );
                }

                $data = $contributor->compile($modules);
                $this->assertExportable($data, $key, $className, $key);

                $owners[$key] = $className;
                $sections[$key] = $data;
            }
        }

        return $sections;
    }

    /**
     * @throws DiscoveryCacheException|ContainerExceptionInterface
     */
    private function resolveContributor(
        ModuleManifest $module,
        mixed $className,
    ): DiscoveryCacheContributorInterface {
        if (
            !is_string($className)
            || !class_exists($className)
        ) {
            throw DiscoveryCacheException::invalidContributor(
                moduleName: $module->name,
                className: is_string($className) ? $className : get_debug_type($className),
                reason: 'the class does not exist',
            );
        }

        if (!is_a($className, DiscoveryCacheContributorInterface::class, true)) {
            throw DiscoveryCacheException::invalidContributor(
                moduleName: $module->name,
                className: $className,
                reason: 'it does not implement ' . DiscoveryCacheContributorInterface::class,
            );
        }

        /** @var DiscoveryCacheContributorInterface */
        return $this->container->get($className);
    }

    /**
     * Only scalars, null and arrays survive var_export() as plain data.
     *
     * @throws DiscoveryCacheException
     */
    private function assertExportable(
        mixed $value,
        string $key,
        string $className,
        string $location,
    ): void {
        if (is_array($value)) {
            foreach ($value as $index => $item) {
                $this->assertExportable($item, $key, $className, "$location.$index");
            }

            return;
        }

        if (
            $value === null
            || is_scalar($value)
        ) {
            return;
        }

        throw DiscoveryCacheException::unexportableSection(
            key: $key,
            className: $className,
            reason: "$location is a " . get_debug_type($value),
        );
    }
}
