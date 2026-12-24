<?php

declare(strict_types=1);

namespace Marko\Authorization;

use Marko\Authorization\Contracts\GateHookInterface;
use Marko\Authorization\Discovery\GateHookCacheContributor;
use Marko\Authorization\Discovery\GateHookDefinition;
use Marko\Authorization\Discovery\GateHookDiscovery;
use Marko\Authorization\Exceptions\GateHookException;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Contracts\ResettableInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Module\ModuleRepositoryInterface;
use Override;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * The #[GateHook] classes the Gate runs before closures and policies.
 *
 * A boot from the discovery cache reads the 'gate_hooks' section; any other
 * boot scans the enabled modules. Either way it happens once, on the first
 * call to hooks(). Each hook is built through the container, so hooks can
 * inject their dependencies, and kept until reset().
 */
class GateHookRegistry implements ResettableInterface
{
    /** @var array<int, GateHookDefinition>|null */
    private ?array $definitions = null;

    /** @var array<int, GateHookInterface>|null */
    private ?array $hooks = null;

    public function __construct(
        private readonly CachedDiscovery $cachedDiscovery,
        private readonly GateHookCacheContributor $gateHookCacheContributor,
        private readonly GateHookDiscovery $gateHookDiscovery,
        private readonly ModuleRepositoryInterface $moduleRepository,
        private readonly ContainerInterface $container,
    ) {}

    /**
     * The hooks in run order, highest priority first.
     *
     * @return array<int, GateHookInterface>
     * @throws DiscoveryCacheException|GateHookException|ContainerExceptionInterface|NotFoundExceptionInterface
     */
    public function hooks(): array
    {
        if ($this->hooks === null) {
            $hooks = [];

            foreach ($this->definitions() as $definition) {
                /** @var GateHookInterface $hook */
                $hook = $this->container->get($definition->className);
                $hooks[] = $hook;
            }

            $this->hooks = $hooks;
        }

        return $this->hooks;
    }

    /**
     * Forget the built hooks, so the next call resolves them from the
     * container again. The definitions stay: a reset never scans the modules
     * again.
     */
    #[Override]
    public function reset(): void
    {
        $this->hooks = null;
    }

    /**
     * @return array<int, GateHookDefinition>
     * @throws DiscoveryCacheException|GateHookException
     */
    private function definitions(): array
    {
        if ($this->definitions === null) {
            $section = $this->cachedDiscovery->section(GateHookCacheContributor::KEY);
            $this->definitions = $section !== null
                ? $this->gateHookCacheContributor->hydrate($section)
                : $this->gateHookDiscovery->discoverAll($this->moduleRepository->all());
        }

        return $this->definitions;
    }
}
