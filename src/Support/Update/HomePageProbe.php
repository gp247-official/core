<?php

namespace GP247\Core\Support\Update;

use Illuminate\Support\Facades\Http;

/**
 * Opens the home page once after an update, so a site that no longer answers is said at once.
 * It only ever gives a sentence to show: many hosts do not let a server call itself, and that
 * is not a failed update.
 *
 * @aidlc-unit system-cli
 * @aidlc-story US-CLI-update-check-preview
 */
final class HomePageProbe
{
    /**
     * @param string|null $url Defaults to APP_URL.
     * @return array{checked: bool, status: int|null, warning: string|null} warning is null when the page answers.
     */
    public static function run(?string $url = null): array
    {
        $url = trim((string) ($url ?? config('app.url')));
        if (preg_match('#^https?://[^/\s]+#i', $url) !== 1) {
            return ['checked' => false, 'status' => null, 'warning' => null];
        }
        try {
            $status = Http::connectTimeout(3)->timeout(10)->withHeaders(['User-Agent' => 'GP247 update check'])->get($url)->status();
        } catch (\Throwable $e) {
            return ['checked' => true, 'status' => null, 'warning' => 'Could not open ' . $url . ' from this server to check it: open the site in a browser. (Some hosts do not let a server call itself.)'];
        }
        if ($status < 500) {
            return ['checked' => true, 'status' => $status, 'warning' => null];
        }

        return ['checked' => true, 'status' => $status, 'warning' => $status === 503
            ? 'The home page answers 503: the site is in maintenance mode, or it cannot start. Open it in a browser.'
            : 'The home page answers ' . $status . ' after the update. Check storage/logs, then run: php artisan gp247:doctor'];
    }
}
