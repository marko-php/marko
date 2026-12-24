<?php

declare(strict_types=1);

namespace Marko\Config\Observer;

use Marko\Config\Attributes\ConfigSection;
use Marko\Config\ConfigHydrator;
use Marko\Config\ConfigSectionDefinition;
use Marko\Config\Discovery\ConfigSectionDiscovery;
use Marko\Config\Exceptions\ConfigException;
use Marko\Config\Exceptions\ConfigSectionException;
use Marko\Core\Attributes\Observer;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Container\PreferenceRegistry;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Event\ApplicationBooted;
use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Exceptions\PreferenceConflictException;
use Marko\Core\Module\ModuleRepositoryInterface;
use Psr\Container\ContainerExceptionInterface;
use ReflectionClass;

/**
 * Builds every #[ConfigSection] class once while the application boots, so a missing or mistyped
 * key stops the boot and not the first request that needs it. The objects are dropped.
 *
 * The hydrator is taken from the container only when there is a class to check: an application
 * without section classes never builds the config repository at boot. A class the container
 * already holds an object for is skipped: it was built earlier in this boot, or `$configure` or a
 * boot callback supplied the application's own object.
 *
 * A boot from the discovery cache does not check. `marko discovery:cache` always boots live, and a
 * changed environment variable makes the cached config throw, so those values were checked already.
 * One gap: the cache fingerprint does not cover PHP files in `src/` or in a module's `config/`, so
 * code deployed without `discovery:cache` (a new parameter on a section class) meets the old
 * values. It then fails loudly on first use, not at boot.
 */
#[Observer(event: ApplicationBooted::class)]
readonly class CheckConfigSectionsOnBoot
{
    public function __construct(
        private CachedDiscovery $cachedDiscovery,
        private ModuleRepositoryInterface $moduleRepository,
        private ConfigSectionDiscovery $configSectionDiscovery,
        private ConfigSectionDefinition $configSectionDefinition,
        private PreferenceRegistry $preferenceRegistry,
        private ContainerInterface $container,
    ) {}

    /**
     * @throws ConfigException|InvalidDurationException|ModuleException|PreferenceConflictException|ContainerExceptionInterface
     */
    public function handle(
        ApplicationBooted $event,
    ): void {
        if ($this->cachedDiscovery->isCached()) {
            return;
        }

        $resolved = $this->container->resolvedInstances();
        $classes = array_filter(
            $this->configSectionDiscovery->discover($this->moduleRepository->all()),
            fn (string $class): bool => !array_key_exists($class, $resolved),
        );

        if ($classes === []) {
            return;
        }

        $configHydrator = $this->container->get(ConfigHydrator::class);
        $checked = [];

        foreach ($classes as $class) {
            $built = $this->preferenceRegistry->getPreference($class) ?? $class;

            if (isset($checked[$built])) {
                continue;
            }

            $checked[$built] = true;

            if ($this->isOrdinaryClass($built, $class)) {
                continue;
            }

            $configHydrator->hydrate($built);
        }
    }

    /**
     * Whether a Preference is an ordinary class the container autowires: it has no #[ConfigSection] and a
     * constructor of its own. One that has no attribute but inherits the constructor of the section class
     * it replaces cannot be built from config, and PHP does not inherit the attribute with it.
     *
     * @param class-string $built
     * @param class-string $replaced
     *
     * @throws ConfigSectionException
     */
    private function isOrdinaryClass(
        string $built,
        string $replaced,
    ): bool {
        $reflection = new ReflectionClass($built);

        if ($reflection->getAttributes(ConfigSection::class) !== []) {
            return false;
        }

        if ($reflection->getConstructor()?->getDeclaringClass()->getName() === $built) {
            return true;
        }

        throw ConfigSectionException::inheritedConstructor(
            preference: $built,
            replaced: $replaced,
            section: $this->configSectionDefinition->sectionName(new ReflectionClass($replaced)),
        );
    }
}
