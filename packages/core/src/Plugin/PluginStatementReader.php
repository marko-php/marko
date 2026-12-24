<?php

declare(strict_types=1);

namespace Marko\Core\Plugin;

use Error;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\ClassFileParser;
use Marko\Core\Discovery\DiscoverySkip;
use Marko\Core\Discovery\DiscoverySkips;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PluginException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Module\ModuleManifest;
use ReflectionClass;
use ReflectionException;

/**
 * Turns the plugin keys of every module.php into list and switch statements.
 */
readonly class PluginStatementReader
{
    public function __construct(
        private ClassFileParser $classFileParser = new ClassFileParser(),
    ) {}

    /**
     * @param array<ModuleManifest> $modules
     * @param array<PluginDefinition> $definitions All discovered plugin definitions
     * @return array{lists: array<PluginListStatement>, switches: array<PluginSwitchStatement>}
     * @throws Error|ModuleException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function read(
        array $modules,
        array $definitions,
        PreferenceRegistry $preferenceRegistry,
    ): array {
        $lists = [];
        $switches = [];

        foreach ($modules as $module) {
            $moduleFile = $module->modulePhpPath();

            foreach ($module->plugins as $declaredTarget => $methods) {
                $missing = PluginException::unknownTargetClass(
                    module: $module->name,
                    moduleFile: $moduleFile,
                    targetClass: $declaredTarget,
                );

                if (!$this->isAvailable($module, $modules, $declaredTarget, $missing)) {
                    continue;
                }

                $targetClass = $preferenceRegistry->getPreference($declaredTarget) ?? $declaredTarget;

                foreach ($methods as $method => $entries) {
                    if (
                        !$this->hasMethod($targetClass, $method)
                        && !$this->hasMethod($declaredTarget, $method)
                    ) {
                        throw PluginException::unknownTargetMethod(
                            module: $module->name,
                            moduleFile: $moduleFile,
                            targetClass: $declaredTarget,
                            method: $method,
                        );
                    }

                    array_push($lists, ...$this->listStatements($module, $targetClass, $method, $entries));

                    foreach (['disabled' => false, 'enabled' => true] as $key => $enabled) {
                        foreach ($entries[$key] ?? [] as $pluginClass) {
                            if ($this->keepsEntry(
                                $module,
                                $modules,
                                $pluginClass,
                                $definitions,
                                $preferenceRegistry,
                                $key,
                                $targetClass,
                                $method,
                            )) {
                                $switches[] = $this->switchStatement(
                                    $module,
                                    $pluginClass,
                                    $enabled,
                                    $targetClass,
                                    $method,
                                );
                            }
                        }
                    }
                }
            }

            foreach (['disabledPlugins' => false, 'enabledPlugins' => true] as $key => $enabled) {
                foreach ($module->$key as $pluginClass) {
                    if ($this->keepsEntry($module, $modules, $pluginClass, $definitions, $preferenceRegistry, $key)) {
                        $switches[] = $this->switchStatement($module, $pluginClass, $enabled);
                    }
                }
            }
        }

        return ['lists' => $lists, 'switches' => $switches];
    }

    /**
     * Whether the class an entry names can be used.
     *
     * @param array<ModuleManifest> $modules The enabled modules
     * @return bool False when the entry is dropped: discovery skipped the class, the class of a disabled module
     *              cannot be loaded, or the class is missing and the module suggests its package
     * @throws Error|ModuleException|PluginException|ReflectionException The given exception, for a class that is
     *         missing
     */
    private function isAvailable(
        ModuleManifest $module,
        array $modules,
        string $className,
        PluginException $missing,
    ): bool {
        $moduleFile = $module->modulePhpPath();
        // A suggested package that is one of the modules is there, so a class of it cannot be optional
        $present = array_values(array_map(
            fn (ModuleManifest $enabled): string => strtolower($enabled->name),
            $modules,
        ));

        $unloadable = null;

        try {
            if ($this->isDeclared($className)) {
                return true;
            }
        } catch (Error $error) {
            $unloadable = $error;
        }

        if ($this->isUnloadableInDisabledModule($className, $modules)) {
            return false;
        }

        if ($unloadable !== null) {
            // Skips the class itself; the lookup below then records the skip of this entry
            $this->skipUnloadableClass($className, $unloadable, $present);
        }

        // A class whose own file was skipped. A skip of an entry names the class it could not find, and
        // only counts for the module that suggests its package.
        $skipped = array_find(
            DiscoverySkips::all(),
            fn (DiscoverySkip $skip): bool => $skip->className === $className
                && $skip->missingClass !== $className,
        );

        if ($skipped !== null) {
            DiscoverySkips::record(
                new DiscoverySkip($moduleFile, $className, $skipped->missingClass, $skipped->missingPackage),
            );

            return false;
        }

        if ($this->classFileParser->skipForSuggestedPackage($moduleFile, $className, $className, $present)) {
            return false;
        }

        throw $missing;
    }

    /**
     * Whether a class that is not declared is one of a disabled module, such as one whose parent class is
     * missing. PHP includes a class file once, so the file is looked up among the included files: that also
     * answers for a class that was asked for before.
     *
     * @param array<ModuleManifest> $modules The enabled modules
     * @throws ModuleException
     */
    private function isUnloadableInDisabledModule(
        string $className,
        array $modules,
    ): bool {
        $parts = explode('\\', $className);
        $fileName = end($parts) . '.php';

        return array_any(
            get_included_files(),
            fn (string $file): bool => basename($file) === $fileName
                && in_array($className, $this->classFileParser->extractClassNames($file), true)
                && $this->isInDisabledModule($file, $modules),
        );
    }

    /**
     * Skip a class that cannot be loaded because it needs a package that its own module suggests.
     *
     * @param list<string> $present The packages of the enabled modules
     * @throws Error|ModuleException
     */
    private function skipUnloadableClass(
        string $className,
        Error $error,
        array $present,
    ): void {
        $missingClass = MarkoException::extractMissingClass($error);

        if (
            $missingClass === null
            || MarkoException::inferBasePackageName($missingClass) === null
        ) {
            throw $error;
        }

        if (!$this->classFileParser->skipForSuggestedPackage(
            $error->getFile(),
            $className,
            $missingClass,
            $present,
        )) {
            throw ModuleException::missingClassInFile(
                filePath: $error->getFile(),
                className: $className,
                missingClass: $missingClass,
                previous: $error,
            );
        }
    }

    /**
     * Class names are compared as written everywhere else, so another case is another name.
     *
     * @throws Error|ReflectionException
     */
    private function isDeclared(
        string $className,
    ): bool {
        $exists = class_exists($className)
            || interface_exists($className);

        return $exists
            && new ReflectionClass($className)->getName() === $className;
    }

    /**
     * Method names are case-sensitive, and hasMethod() is not.
     *
     * @param class-string $className
     * @throws ReflectionException
     */
    private function hasMethod(
        string $className,
        string $method,
    ): bool {
        $reflection = new ReflectionClass($className);

        return $reflection->hasMethod($method)
            && $reflection->getMethod($method)->getName() === $method;
    }

    /**
     * The lists of one method, with their entries as written: only a winning list is checked.
     *
     * @param class-string $targetClass
     * @param array<string, array<int, class-string>> $entries
     * @return array<PluginListStatement>
     */
    private function listStatements(
        ModuleManifest $module,
        string $targetClass,
        string $method,
        array $entries,
    ): array {
        $lists = [];

        foreach (['before', 'after'] as $timing) {
            if (isset($entries[$timing])) {
                $lists[] = new PluginListStatement(
                    $module->name,
                    $module->source,
                    $targetClass,
                    $method,
                    $timing,
                    $entries[$timing],
                );
            }
        }

        return $lists;
    }

    /**
     * Check one plugin class a module.php names, in a list or in a switch.
     *
     * @param array<ModuleManifest> $modules The enabled modules
     * @param array<PluginDefinition> $definitions All discovered plugin definitions
     * @param 'before'|'after'|'disabled'|'enabled'|'disabledPlugins'|'enabledPlugins' $key The key the entry is in
     * @param class-string|null $targetClass The canonical target; null, like $method, for a whole-plugin key
     * @return bool True to keep the entry, false to drop it without an error
     * @throws Error|ModuleException|PluginException|PreferenceConflictException|ReflectionException
     */
    public function keepsEntry(
        ModuleManifest $module,
        array $modules,
        string $pluginClass,
        array $definitions,
        PreferenceRegistry $preferenceRegistry,
        string $key,
        ?string $targetClass = null,
        ?string $method = null,
    ): bool {
        if ($targetClass === null) {
            $subject = "'$key'";
            $line = "'$key' => [MyPlugin::class]";
        } else {
            $subject = "'$key' for '$targetClass::$method()'";
            // A list without the marker is itself an error
            $names = in_array($key, ['before', 'after'], true)
                ? 'MyPlugin::class, OtherPlugins::class'
                : 'MyPlugin::class';
            $line = "'plugins' => [\\$targetClass::class => ['$method' => ['$key' => [$names]]]]";
        }

        $moduleFile = $module->modulePhpPath();
        $missing = PluginException::unknownPluginClass(
            module: $module->name,
            moduleFile: $moduleFile,
            subject: $subject,
            pluginClass: $pluginClass,
            line: $line,
        );

        if (!$this->isAvailable($module, $modules, $pluginClass, $missing)) {
            return false;
        }

        if (new ReflectionClass($pluginClass)->getAttributes(Plugin::class) === []) {
            throw PluginException::entryIsNotAPlugin(
                module: $module->name,
                moduleFile: $moduleFile,
                subject: $subject,
                pluginClass: $pluginClass,
                line: $line,
            );
        }

        $definition = array_find(
            $definitions,
            fn (PluginDefinition $definition): bool => $definition->pluginClass === $pluginClass,
        );

        if ($definition === null) {
            $file = new ReflectionClass($pluginClass)->getFileName();

            if (
                $file !== false
                && $this->isInEnabledModule($file, $modules)
            ) {
                throw PluginException::entryOutsideSource(
                    module: $module->name,
                    moduleFile: $moduleFile,
                    subject: $subject,
                    pluginClass: $pluginClass,
                    file: $file,
                    line: $line,
                );
            }

            // Any other plugin that discovery did not return belongs to a disabled module
            return false;
        }

        if ($targetClass === null) {
            return true;
        }

        $listTiming = in_array($key, ['before', 'after'], true) ? $key : null;
        $ofInterface = $this->isInterfaceOf($definition->targetClass, $targetClass);

        // A list, unlike a switch, can name a plugin of an interface of its class
        if (
            $ofInterface
            && $listTiming === null
            && $this->timingsOf($definition, $method, true) !== []
        ) {
            throw PluginException::switchOfInterfacePlugin(
                module: $module->name,
                moduleFile: $moduleFile,
                subject: $subject,
                pluginClass: $pluginClass,
                interface: $definition->targetClass,
                // As the interface spells it
                method: new ReflectionClass($definition->targetClass)->getMethod($method)->getName(),
                key: $key,
            );
        }

        $actsOnInterface = $ofInterface
            && $listTiming !== null;
        // An interface can spell the method in another case than the class
        $timings = $actsOnInterface
            ? $this->timingsOf($definition, $method, true)
            : $this->timingsOn($definition, $preferenceRegistry, $targetClass, $method);

        if (
            $timings === []
            || (
                $listTiming !== null
                && !in_array($listTiming, $timings, true)
            )
        ) {
            throw PluginException::entryDoesNotAct(
                module: $module->name,
                moduleFile: $moduleFile,
                subject: $subject,
                pluginClass: $pluginClass,
                line: $line,
                listTiming: $timings === [] ? null : $listTiming,
                targetClass: $targetClass,
                interfaces: $listTiming === null ? [] : $this->interfacesOf($targetClass),
            );
        }

        return true;
    }

    /**
     * Whether a file belongs to a Marko module that is not one of the enabled modules.
     *
     * @param array<ModuleManifest> $modules The enabled modules
     * @throws ModuleException
     */
    private function isInDisabledModule(
        string $file,
        array $modules,
    ): bool {
        $composerFile = $this->classFileParser->findNearestComposerFile((string) realpath($file));

        if (
            $composerFile === null
            || $this->isInEnabledModule($file, $modules)
        ) {
            return false;
        }

        $composer = json_decode($this->classFileParser->readSource($composerFile), true);

        return is_array($composer)
            && ($composer['extra']['marko']['module'] ?? false) === true;
    }

    /**
     * Whether the package a file belongs to is one of the modules. The nearest composer.json decides, so a
     * package inside the directory of a module is not that module. Real paths are compared, because a path
     * repository is a symlink.
     *
     * @param array<ModuleManifest> $modules The enabled modules
     */
    private function isInEnabledModule(
        string $file,
        array $modules,
    ): bool {
        $composerFile = $this->classFileParser->findNearestComposerFile((string) realpath($file));

        return $composerFile !== null
            && array_any(
                $modules,
                // realpath('') is the working directory, not a module
                fn (ModuleManifest $module): bool => $module->path !== ''
                    && realpath($module->path) === dirname($composerFile),
            );
    }

    /**
     * When a plugin acts on a method of a target.
     *
     * @return list<'before'|'after'>
     * @throws PreferenceConflictException
     */
    private function timingsOn(
        PluginDefinition $definition,
        PreferenceRegistry $preferenceRegistry,
        string $targetClass,
        string $method,
    ): array {
        $actsOnClass = $preferenceRegistry->getPreference($definition->targetClass) ?? $definition->targetClass;

        return $actsOnClass === $targetClass
            ? $this->timingsOf($definition, $method)
            : [];
    }

    /**
     * The interfaces whose plugins a list on the target can name; none for an interface.
     *
     * @param class-string $targetClass
     * @return list<class-string>
     */
    private function interfacesOf(
        string $targetClass,
    ): array {
        return interface_exists($targetClass)
            ? []
            : array_values(class_implements($targetClass) ?: []);
    }

    private function isInterfaceOf(
        string $interface,
        string $class,
    ): bool {
        return interface_exists($interface)
            && !interface_exists($class)
            && is_subclass_of($class, $interface);
    }

    /**
     * @return list<'before'|'after'>
     */
    private function timingsOf(
        PluginDefinition $definition,
        string $method,
        bool $ignoreCase = false,
    ): array {
        $hooks = fn (array $methods): bool => isset($methods[$method])
            || (
                $ignoreCase
                && array_key_exists(strtolower($method), array_change_key_case($methods))
            );

        return array_keys(array_filter([
            'before' => $hooks($definition->beforeMethods),
            'after' => $hooks($definition->afterMethods),
        ]));
    }

    /**
     * @param class-string $pluginClass
     * @param class-string|null $targetClass
     */
    private function switchStatement(
        ModuleManifest $module,
        string $pluginClass,
        bool $enabled,
        ?string $targetClass = null,
        ?string $method = null,
    ): PluginSwitchStatement {
        return new PluginSwitchStatement(
            $module->name,
            $module->source,
            $pluginClass,
            $enabled,
            $targetClass,
            $method,
        );
    }
}
