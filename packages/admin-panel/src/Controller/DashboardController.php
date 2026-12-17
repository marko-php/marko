<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Controller;

use Marko\AdminAuth\AdminGuardResolver;
use Marko\AdminAuth\Entity\AdminUserInterface;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\AdminPanel\Config\AdminPanelConfigInterface;
use Marko\AdminPanel\Dashboard\DashboardWidgetRenderer;
use Marko\AdminPanel\Menu\AdminMenuBuilderInterface;
use Marko\Authentication\Exceptions\AuthException;
use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Http\Request;
use Marko\Routing\Http\Response;
use Marko\Session\Contracts\SessionInterface;
use Marko\View\ViewInterface;
use Throwable;

#[RoutePrefix(config: 'admin.route_prefix')]
class DashboardController
{
    public function __construct(
        private readonly ViewInterface $view,
        private readonly AdminMenuBuilderInterface $menuBuilder,
        private readonly AdminGuardResolver $adminGuard,
        private readonly AdminPanelConfigInterface $config,
        private readonly DashboardWidgetRenderer $dashboardWidgetRenderer,
        private readonly SessionInterface $session,
    ) {}

    /**
     * Shows only the sections and sidebar menu items the current admin user can
     * reach. A user that is not an admin user sees none; AdminAuthMiddleware
     * already rejects them, so this only keeps the page closed if it is reached
     * without it.
     *
     * @throws AuthException|ConfigNotFoundException|Throwable
     */
    #[Get(path: '/')]
    #[Middleware(AdminAuthMiddleware::class)]
    public function index(
        Request $request,
    ): Response {
        $user = $this->adminGuard->guard()->user();

        $sections = [];
        $menuItems = [];
        $widgets = [];

        if ($user instanceof AdminUserInterface) {
            $widgets = $this->dashboardWidgetRenderer->render($user);
            $sections = $this->menuBuilder->buildDashboardSections($user);
            $menu = $this->menuBuilder->build($user, $request->path());
            $menuItems = array_merge(...array_column($menu, 'items'));
        }

        return $this->view->render('admin-panel::dashboard/index', [
            'sections' => $sections,
            'widgets' => $widgets,
            'menuItems' => $menuItems,
            'currentUser' => $user,
            'pageTitle' => $this->config->getPageTitle(),
            'flashMessages' => $this->session->flash()->all(),
        ]);
    }
}
