<?php

namespace GP247\Core\AdminShell\Support;

use GP247\Core\AdminShell\Application\AdminRouteAccess;
use GP247\Core\Models\AdminUser;
use Illuminate\Support\Facades\Route;

/**
 * What core knows about each type of admin notice: who should get it, which record it opens and
 * its icon. Types are declared in `gp247-config.admin.notice_types`; one that is not declared goes
 * to administrators and "view all" accounts and opens the list of notices, as before.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-notice-right-people
 * @aidlc-adr admin-shell_notice-type-registry
 */
final class NoticeTypes
{
    /** Icon of a type that declares none. */
    private const DEFAULT_ICON = 'far fa-bell';

    /**
     * Ids of the accounts to tell: switched on, and administrator, "view all" or allowed to open
     * the screen of the type; on a multi-store site only those who look after the record's store.
     *
     * @param string $type
     * @param string $typeId
     * @return array<int, string>
     */
    public static function recipients(string $type, string $typeId = ''): array
    {
        $screen = self::definition($type)['screen'] ?? null;
        $route = is_string($screen) && Route::has($screen) ? Route::getRoutes()->getByName($screen) : null;
        $path = $route !== null ? ltrim(route($screen, [], false), '/') : '';

        $ids = AdminUser::query()->with(['roles.permissions', 'permissions'])->where('status', 1)->get()
            ->filter(static fn (AdminUser $user): bool => $user->isAdministrator() || $user->isViewAll()
                || ($route !== null && AdminRouteAccess::allows($user, 'GET', $route, $path)))
            ->map(static fn (AdminUser $user): string => (string) $user->id)->values()->all();

        $filter = config('gp247-config.admin.notice_store_filter');
        $storeId = self::ask($type, 'store', $typeId);
        if ($storeId === null || !is_callable($filter)) {
            return $ids;
        }

        return array_values(array_map('strval', (array) $filter($ids, $storeId)));
    }

    /**
     * Admin URL of the record, or null when the type has none or the signed-in account cannot open it.
     *
     * @param string $type
     * @param string $typeId
     * @return string|null
     */
    public static function url(string $type, string $typeId): ?string
    {
        $screen = self::definition($type)['screen'] ?? null;
        if (is_string($screen) && !AdminScreenAccess::opens($screen)) {
            return null;
        }

        return self::ask($type, 'url', $typeId);
    }

    /**
     * @param string $type
     * @return string Font Awesome classes.
     */
    public static function icon(string $type): string
    {
        return (string) (self::definition($type)['icon'] ?? self::DEFAULT_ICON);
    }

    /**
     * @param string $type
     * @return array<string, mixed>
     */
    private static function definition(string $type): array
    {
        return (array) (config('gp247-config.admin.notice_types', [])[$type] ?? []);
    }

    /**
     * Answer of one of the callables of a type. A failure is reported and counts as no answer: a
     * notice must never break the order (or the click) it is about.
     *
     * @param string $type
     * @param string $what "url" or "store".
     * @param string $typeId
     * @return string|null
     */
    private static function ask(string $type, string $what, string $typeId): ?string
    {
        $callable = self::definition($type)[$what] ?? null;
        if (!is_callable($callable)) {
            return null;
        }
        try {
            $answer = $callable($typeId);
        } catch (\Throwable $e) {
            gp247_report('Admin notice type ' . $type . ' (' . $what . '): ' . $e->getMessage());

            return null;
        }

        return is_scalar($answer) && (string) $answer !== '' ? (string) $answer : null;
    }
}
