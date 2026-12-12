<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Observer;

use Marko\Admin\Discovery\DiscoveredDashboardWidgets;
use Marko\Admin\Exceptions\AdminException;
use Marko\AdminAuth\Contracts\PermissionRegistryInterface;
use Marko\AdminAuth\Exceptions\AdminAuthException;
use Marko\AdminAuth\RegisteredPermission;
use Marko\Core\Attributes\Observer;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Discovery\CachedDiscovery;
use Marko\Core\Event\ApplicationBooted;
use Marko\Core\Exceptions\DiscoveryCacheException;
use Marko\Core\Exceptions\ModuleException;
use Psr\Container\ContainerExceptionInterface;
use ReflectionException;

/**
 * Fails a live boot when a #[DashboardWidget] names a permission that is not registered.
 *
 * Runs after every module boot callback (ApplicationBooted), so permissions an app
 * registers by hand in its own boot callback already exist. Live boots cover development
 * and `marko discovery:cache`, which always boots live, so a broken permission never
 * reaches a cache.
 *
 * A boot served from the discovery cache does nothing: the cache was built by a live
 * boot that passed this check. The only collaborators resolved before that early return
 * are the two injected here.
 */
#[Observer(event: ApplicationBooted::class)]
readonly class CheckWidgetPermissionsOnBoot
{
    public function __construct(
        private CachedDiscovery $cachedDiscovery,
        private ContainerInterface $container,
    ) {}

    /**
     * @throws AdminAuthException|AdminException|ContainerExceptionInterface|DiscoveryCacheException|ModuleException|ReflectionException
     */
    public function handle(
        ApplicationBooted $event,
    ): void {
        if ($this->cachedDiscovery->isCached()) {
            return;
        }

        $registeredKeys = array_map(
            fn (RegisteredPermission $permission): string => $permission->key,
            $this->container->get(PermissionRegistryInterface::class)->all(),
        );

        foreach ($this->container->get(DiscoveredDashboardWidgets::class)->all() as $widget) {
            if (
                $widget->permission !== ''
                && !in_array($widget->permission, $registeredKeys, true)
            ) {
                throw AdminAuthException::unknownWidgetPermission(
                    widgetId: $widget->id,
                    widgetClass: $widget->className,
                    permission: $widget->permission,
                );
            }
        }
    }
}
