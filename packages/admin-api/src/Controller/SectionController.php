<?php

declare(strict_types=1);

namespace Marko\AdminApi\Controller;

use JsonException;
use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\Contracts\AdminSectionRegistryInterface;
use Marko\Admin\Contracts\MenuItemInterface;
use Marko\Admin\Exceptions\AdminException;
use Marko\Admin\Exceptions\AdminSectionNotFoundException;
use Marko\AdminApi\ApiResponse;
use Marko\AdminAuth\AdminGuardResolver;
use Marko\AdminAuth\Contracts\PermissionRegistryInterface;
use Marko\AdminAuth\Entity\AdminUserInterface;
use Marko\AdminAuth\Middleware\AdminAuthMiddleware;
use Marko\Authentication\AuthenticatableInterface;
use Marko\Routing\Attributes\Get;
use Marko\Routing\Attributes\Middleware;
use Marko\Routing\Attributes\RoutePrefix;
use Marko\Routing\Exceptions\HttpException;
use Marko\Routing\Http\Response;

#[Middleware(AdminAuthMiddleware::class)]
#[RoutePrefix('/api/v1', config: 'admin.route_prefix')]
readonly class SectionController
{
    public function __construct(
        private AdminSectionRegistryInterface $sectionRegistry,
        private AdminGuardResolver $adminGuard,
        private PermissionRegistryInterface $permissionRegistry,
    ) {}

    /**
     * @throws JsonException
     */
    #[Get('/sections')]
    public function index(): Response
    {
        $user = $this->adminGuard->guard()->user();
        $sections = array_values(array_filter(
            $this->sectionRegistry->all(),
            $this->userCanAccessSection($user, ?),
        ));

        $data = array_map(
            static fn (AdminSectionInterface $section): array => [
                'id' => $section->getId(),
                'label' => $section->getLabel(),
                'icon' => $section->getIcon(),
                'sort_order' => $section->getSortOrder(),
            ],
            $sections,
        );

        return ApiResponse::success(data: $data);
    }

    /**
     * @throws AdminException|HttpException|JsonException
     */
    #[Get('/sections/{id}')]
    public function show(
        string $id,
    ): Response {
        $user = $this->adminGuard->guard()->user();

        if (!$user instanceof AdminUserInterface) {
            throw $this->sectionNotFound($id);
        }

        try {
            $section = $this->sectionRegistry->get($id);
        } catch (AdminSectionNotFoundException $e) {
            throw $this->sectionNotFound($id, $e);
        }

        if (!$this->userCanAccessSection($user, $section)) {
            throw $this->sectionNotFound($id);
        }

        $menuItems = array_map(
            static fn (MenuItemInterface $menuItem): array => [
                'id' => $menuItem->getId(),
                'label' => $menuItem->getLabel(),
                'url' => $menuItem->getUrl(),
                'icon' => $menuItem->getIcon(),
                'sort_order' => $menuItem->getSortOrder(),
                'permission' => $menuItem->getPermission(),
            ],
            array_values(array_filter(
                $section->getMenuItems(),
                $this->userCanAccessMenuItem($user, ?),
            )),
        );

        return ApiResponse::success(data: [
            'id' => $section->getId(),
            'label' => $section->getLabel(),
            'icon' => $section->getIcon(),
            'sort_order' => $section->getSortOrder(),
            'menu_items' => $menuItems,
        ]);
    }

    /**
     * An inaccessible section answers like a missing one, so the API never
     * reveals which section IDs exist to a user who cannot see them.
     */
    private function sectionNotFound(
        string $id,
        ?AdminSectionNotFoundException $previous = null,
    ): HttpException {
        return new HttpException(
            statusCode: 404,
            message: "Section '$id' not found",
            previous: $previous,
        );
    }

    /**
     * Only an admin user can see a section. AdminAuthMiddleware already rejects
     * anyone else; this keeps the controller closed on its own if it is ever
     * reached without that middleware.
     */
    private function userCanAccessSection(
        ?AuthenticatableInterface $user,
        AdminSectionInterface $section,
    ): bool {
        if (!$user instanceof AdminUserInterface) {
            return false;
        }

        $menuItems = $section->getMenuItems();

        if (empty($menuItems)) {
            return true;
        }

        return array_any(
            $menuItems,
            $this->userCanAccessMenuItem($user, ?),
        );
    }

    private function userCanAccessMenuItem(
        AdminUserInterface $user,
        MenuItemInterface $menuItem,
    ): bool {
        $permission = $menuItem->getPermission();

        if (
            $permission === ''
            || $user->hasPermission($permission)
        ) {
            return true;
        }

        return array_any(
            $user->getPermissionKeys(),
            $this->permissionRegistry->matches(?, $permission),
        );
    }
}
