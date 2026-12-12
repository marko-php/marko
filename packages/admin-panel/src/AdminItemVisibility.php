<?php

declare(strict_types=1);

namespace Marko\AdminPanel;

use Marko\AdminAuth\Entity\AdminUserInterface;

/**
 * The one rule for whether an admin user sees a menu item or a dashboard widget.
 */
class AdminItemVisibility
{
    /**
     * An empty permission is visible to everyone, otherwise the user needs it (wildcards included).
     */
    public static function allows(
        AdminUserInterface $user,
        string $permission,
    ): bool {
        return $permission === ''
            || $user->hasPermission($permission);
    }
}
