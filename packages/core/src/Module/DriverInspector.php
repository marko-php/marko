<?php

declare(strict_types=1);

namespace Marko\Core\Module;

use Marko\Core\Plugin\PluginInterceptedInterface;
use ReflectionClass;

/**
 * Turns a driver object into the name a user recognises: the package that
 * ships it and its class, with any plugin interceptors unwrapped.
 */
readonly class DriverInspector
{
    public function __construct(
        private ModuleRepositoryInterface $moduleRepository,
    ) {}

    public function inspect(
        object $driver,
    ): BoundDriver {
        while ($driver instanceof PluginInterceptedInterface) {
            $driver = $driver->getPluginTarget();
        }

        // PHP names an anonymous class after its parent or first interface, so
        // the namespace would point at the package of that type, not at a driver.
        if (new ReflectionClass($driver)->isAnonymous()) {
            return new BoundDriver($driver::class, null);
        }

        return new BoundDriver($driver::class, $this->owner($driver::class));
    }

    /**
     * The module whose PSR-4 prefix is the longest one the class starts with.
     *
     * @param class-string $class
     */
    private function owner(
        string $class,
    ): ?string {
        $owner = null;
        $longest = 0;

        foreach ($this->moduleRepository->all() as $module) {
            foreach (array_keys($module->autoload) as $prefix) {
                if (
                    str_starts_with($class, $prefix)
                    && strlen($prefix) > $longest
                ) {
                    $owner = $module->name;
                    $longest = strlen($prefix);
                }
            }
        }

        return $owner;
    }
}
