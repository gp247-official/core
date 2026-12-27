<?php

namespace GP247\Core\AdminShell\Support;

use GP247\Core\AdminShell\Domain\AdminUserContract;
use Illuminate\Support\Facades\Route;

/**
 * Whether the signed-in administrator may open an admin screen — for places that show part of a
 * screen's data somewhere else (the blocks of the home page).
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-home-blocks-by-permission
 */
final class AdminScreenAccess
{
    /**
     * Whether an administrator is signed in. False for staff and for anybody without an admin
     * account — a marketplace vendor uses some of the same forms.
     *
     * @return bool
     */
    public static function administrator(): bool
    {
        try {
            return app(AdminUserContract::class)->isAdministrator();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param string $routeName Name of a parameterless GET admin route, e.g. "admin_order.index".
     * @return bool False when the route does not exist or nobody is signed in.
     */
    public static function opens(string $routeName): bool
    {
        if (!Route::has($routeName)) {
            return false;
        }
        $user = app(AdminUserContract::class);

        return $user->isAdministrator()
            || $user->isViewAll()
            || $user->canAccessUrl(ltrim(route($routeName, [], false), '/'), 'GET');
    }
}
