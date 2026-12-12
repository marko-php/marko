<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Dashboard;

use Marko\Admin\Contracts\DashboardWidgetRegistryInterface;
use Marko\Admin\Exceptions\AdminException;
use Marko\AdminAuth\Entity\AdminUserInterface;
use Marko\AdminPanel\AdminItemVisibility;
use Marko\Core\Container\ContainerInterface;
use Marko\Core\Environment\AppEnvironment;
use Marko\Log\Contracts\LoggerInterface;
use Throwable;

/**
 * Renders the dashboard widgets the user may see.
 */
readonly class DashboardWidgetRenderer
{
    private const string FAILURE_HTML = '<p class="widget-error">This widget could not be loaded</p>';

    public function __construct(
        private DashboardWidgetRegistryInterface $dashboardWidgetRegistry,
        private AppEnvironment $appEnvironment,
        private ContainerInterface $container,
    ) {}

    /**
     * @return list<RenderedDashboardWidget>
     * @throws Throwable
     */
    public function render(
        AdminUserInterface $user,
    ): array {
        $rendered = [];

        foreach ($this->dashboardWidgetRegistry->definitions() as $definition) {
            if (!AdminItemVisibility::allows($user, $definition->permission)) {
                continue;
            }

            try {
                $html = $this->dashboardWidgetRegistry->get($definition->id)->render();
            } catch (Throwable $failure) {
                if ($this->appEnvironment->isDevelopment()) {
                    throw $failure;
                }

                $this->log($definition->id, $failure);
                $html = self::FAILURE_HTML;
            }

            $rendered[] = new RenderedDashboardWidget(
                id: $definition->id,
                label: $definition->label,
                html: $html,
            );
        }

        return $rendered;
    }

    /**
     * The registry wraps a constructor failure in an AdminException created in its own factory,
     * so the file and line that matter are those of the original exception. No trace: call
     * arguments can hold secrets.
     */
    private function log(
        string $id,
        Throwable $failure,
    ): void {
        $origin = $failure instanceof AdminException
            ? $failure->getPrevious() ?? $failure
            : $failure;
        $message = sprintf(
            "[marko/admin-panel] Dashboard widget '%s' could not be loaded: %s: %s in %s:%d",
            $id,
            $origin::class,
            $origin->getMessage(),
            $origin->getFile(),
            $origin->getLine(),
        );

        try {
            if ($this->container->has(LoggerInterface::class)) {
                $this->container->get(LoggerInterface::class)->error($message, ['widget' => $id]);

                return;
            }
        } catch (Throwable $loggerFailure) {
            error_log(sprintf(
                '[marko/admin-panel] The application logger failed: %s: %s',
                $loggerFailure::class,
                $loggerFailure->getMessage(),
            ));
        }

        error_log($message);
    }
}
