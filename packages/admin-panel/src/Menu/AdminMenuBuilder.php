<?php

declare(strict_types=1);

namespace Marko\AdminPanel\Menu;

use Marko\Admin\Contracts\AdminSectionInterface;
use Marko\Admin\Contracts\AdminSectionRegistryInterface;
use Marko\Admin\Contracts\MenuItemInterface;
use Marko\Admin\Exceptions\AdminException;
use Marko\AdminAuth\Entity\AdminUserInterface;
use Marko\AdminPanel\AdminItemVisibility;

class AdminMenuBuilder implements AdminMenuBuilderInterface
{
    public function __construct(
        private readonly AdminSectionRegistryInterface $sectionRegistry,
    ) {}

    /**
     * @return array<int, array{section: AdminSectionInterface, items: array<MenuItemInterface>, active: bool, activeItemId: string|null}>
     * @throws AdminException
     */
    public function build(
        AdminUserInterface $user,
        string $currentPath = '',
    ): array {
        $sections = $this->sectionRegistry->all();
        $menu = [];

        foreach ($sections as $section) {
            $filteredItems = $this->filterItemsByPermission($section->getMenuItems(), $user);
            $sortedItems = $this->sortItems($filteredItems);

            if ($sortedItems === []) {
                continue;
            }

            $sectionActive = false;
            $activeItemId = null;

            foreach ($sortedItems as $item) {
                if (
                    $currentPath !== ''
                    && $item->getUrl() === $currentPath
                ) {
                    $sectionActive = true;
                    $activeItemId = $item->getId();
                }
            }

            $menu[] = [
                'section' => $section,
                'items' => $sortedItems,
                'active' => $sectionActive,
                'activeItemId' => $activeItemId,
            ];
        }

        return $menu;
    }

    /**
     * @return array<AdminSectionInterface>
     * @throws AdminException
     */
    public function buildDashboardSections(
        AdminUserInterface $user,
    ): array {
        $sections = $this->sectionRegistry->all();
        $result = [];

        foreach ($sections as $section) {
            $filteredItems = $this->filterItemsByPermission($section->getMenuItems(), $user);

            if ($filteredItems !== []) {
                $result[] = $section;
            }
        }

        return $result;
    }

    /**
     * @param array<MenuItemInterface> $items
     * @return array<MenuItemInterface>
     */
    private function filterItemsByPermission(
        array $items,
        AdminUserInterface $user,
    ): array {
        return array_values(array_filter(
            $items,
            static fn (MenuItemInterface $item): bool => AdminItemVisibility::allows($user, $item->getPermission()),
        ));
    }

    /**
     * @param array<MenuItemInterface> $items
     * @return array<MenuItemInterface>
     */
    private function sortItems(
        array $items,
    ): array {
        $sorted = $items;

        usort(
            $sorted,
            static fn (MenuItemInterface $a, MenuItemInterface $b): int => $a->getSortOrder() <=> $b->getSortOrder(),
        );

        return $sorted;
    }
}
