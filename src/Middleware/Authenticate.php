<?php

namespace GP247\Core\Middleware;

use Closure;
use GP247\Core\Support\Health\ProxyTrustObservation;
use GP247\Core\Support\PasswordSession;
use Illuminate\Support\Facades\Auth;

class Authenticate
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure                 $next
     *
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        // WHY: permissions are memoised per process; a new request must read the current ones
        // (US-RBAC-001: granted or revoked permissions apply from the next request).
        \GP247\Core\Models\AdminUser::flushRequestCache();
        $redirectTo = gp247_route_admin('admin.login');
        if (Auth::guard('admin')->guest() && !$this->shouldPassThrough($request)) {
            return redirect()->guest($redirectTo);
        }
        if (Auth::guard('admin')->check() && $this->sessionEndedByRestore($request)) {
            // A post-incident restore ended every admin session signed in before it.
            Auth::guard('admin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->guest($redirectTo);
        }
        if (PasswordSession::ended('admin', $request)) {
            PasswordSession::close('admin', $request);

            return redirect()->guest($redirectTo);
        }
        if (Auth::guard('admin')->check() && $this->isLocked(Auth::guard('admin')->user())) {
            // WHY: the login form only admits active accounts, but a session opened before the
            // account was locked would otherwise keep working until it expires (US-RBAC-001).
            Auth::guard('admin')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect()->guest($redirectTo)
                ->withErrors(['username' => gp247_language_render('admin.rbac.account_locked')]);
        }
        if (Auth::guard('admin')->user()?->isAdministrator()) {
            // WHY here and Administrator only: the page request of the one role that sees System
            // alerts reports the site's proxy chain (trusted_proxies check); visitors and other
            // staff cannot plant a warning that names their own address.
            ProxyTrustObservation::record($request);
        }
        if ($this->mustChangePassword($request)) {
            return redirect(gp247_route_admin('admin.setting'))
                ->with('error', gp247_language_render('admin.password_change_required'));
        }

        return $next($request);
    }

    /**
     * Whether the signed-in account has been locked since its session opened. The column is
     * NOT NULL (default 1), so a missing value only comes from an unsaved stand-in user.
     *
     * @param \Illuminate\Contracts\Auth\Authenticatable|null $user
     * @return bool
     *
     * @aidlc-unit rbac
     * @aidlc-story US-RBAC-001
     */
    protected function isLocked($user): bool
    {
        $status = $user?->getAttribute('status');

        return $status !== null && (int) $status !== 1;
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return bool The session signed in before the last post-incident restore.
     *
     * @aidlc-unit backup-restore
     * @aidlc-story US-backup-restore-post-incident-mode
     */
    protected function sessionEndedByRestore($request): bool
    {
        $at = $request->hasSession() ? $request->session()->get(\GP247\Core\Backup\Application\PostIncidentChecklist::SESSION_AUTH_AT) : null;

        return \GP247\Core\Backup\Application\PostIncidentChecklist::sessionEnded(is_numeric($at) ? (int) $at : null);
    }

    /**
     * An admin whose account was flagged by a post-incident restore reaches only the page that
     * changes the password (and sign-out) until a new password is saved.
     *
     * @param \Illuminate\Http\Request $request
     * @return bool
     *
     * @aidlc-unit backup-restore
     * @aidlc-story US-backup-restore-post-incident-mode
     */
    protected function mustChangePassword($request): bool
    {
        $user = Auth::guard('admin')->user();
        if ($user === null || empty($user->password_change_required)) {
            return false;
        }

        return !in_array($request->route()?->getName(), ['admin.setting', 'admin.post_setting', 'admin.logout'], true);
    }

    /**
     * Determine if the request has a URI that should pass through verification.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return bool
     */
    protected function shouldPassThrough($request)
    {
        $routeName = $request->route()->getName();
        $excepts = [
            'admin.login',
            'admin.post_login',
            'admin.logout',
            'admin.forgot',
            'admin.post_forgot',
            'admin.register',
            'admin.password_reset',
            'admin.password_request',
        ];
        return in_array($routeName, $excepts);
    }
}
