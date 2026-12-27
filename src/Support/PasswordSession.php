<?php

namespace GP247\Core\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Ends the web sessions of an account when its password changes, whoever changes it (the
 * account's own form, "forgot password", an administrator, the command line).
 *
 * A session keeps a mark of the password it signed in with; the auth middleware compares it on
 * every request. WHY not Laravel's AuthenticateSession: it works on the default guard only,
 * while administrators and customers each have their own.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-password-change-ends-sessions
 * @aidlc-adr compat-foundation_password-session-mark
 */
final class PasswordSession
{
    private const KEY = 'gp247_password_mark_';

    /**
     * Mark the current session with the password of $user (sign-in, or the session that has
     * just changed the password and stays open).
     *
     * @param string          $guard
     * @param Authenticatable $user
     * @return void
     */
    public static function mark(string $guard, Authenticatable $user): void
    {
        if (request()->hasSession()) {
            self::put($guard, $user, request());
        }
    }

    /**
     * Whether the password changed since this session signed in. A session opened before the
     * mark existed is marked now, so updating the site signs nobody out.
     *
     * @param string  $guard
     * @param Request $request
     * @return bool
     */
    public static function ended(string $guard, Request $request): bool
    {
        $user = Auth::guard($guard)->user();
        if ($user === null || !$request->hasSession()) {
            return false;
        }
        $stored = $request->session()->get(self::KEY . $guard);
        // Another account than the marked one signed in without the usual event: a new sign-in.
        if (!is_array($stored) || (string) ($stored['id'] ?? '') !== (string) $user->getAuthIdentifier()) {
            self::put($guard, $user, $request);

            return false;
        }

        return !hash_equals(self::markOf($guard, $user), (string) ($stored['mark'] ?? ''));
    }

    /**
     * @param string          $guard
     * @param Authenticatable $user
     * @param Request         $request
     * @return void
     */
    private static function put(string $guard, Authenticatable $user, Request $request): void
    {
        $request->session()->put(self::KEY . $guard, ['id' => (string) $user->getAuthIdentifier(), 'mark' => self::markOf($guard, $user)]);
    }

    /**
     * Close the current session of $guard.
     *
     * @param string  $guard
     * @param Request $request
     * @return void
     */
    public static function close(string $guard, Request $request): void
    {
        // WHY this device only: logout() also renews the "remember me" token, which would sign
        // the rightful owner out of the browser the password was changed from.
        Auth::guard($guard)->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * Before a new password is saved: renew the "remember me" token, unless the caller did.
     *
     * @param \Illuminate\Database\Eloquent\Model&Authenticatable $user
     * @return void
     */
    public static function changing($user): void
    {
        if ($user->isDirty('password') && !$user->isDirty($user->getRememberTokenName())) {
            $user->setRememberToken(Str::random(60));
        }
    }

    /**
     * After a new password is saved: a "forgot password" link sent earlier stops working, and
     * the session that made the change stays open.
     *
     * @param string $guard
     * @param string $broker
     * @param \Illuminate\Contracts\Auth\CanResetPassword&Authenticatable $user
     * @return void
     */
    public static function changed(string $guard, string $broker, $user): void
    {
        if ((string) $user->getEmailForPasswordReset() !== '') {
            Password::broker($broker)->deleteToken($user);
        }
        $auth = Auth::guard($guard);
        if ($auth->hasUser() && (string) $auth->id() === (string) $user->getAuthIdentifier()) {
            self::mark($guard, $user);
        }
    }

    /**
     * @param string          $guard
     * @param Authenticatable $user
     * @return string
     */
    private static function markOf(string $guard, Authenticatable $user): string
    {
        return hash_hmac('sha256', $guard . '|' . $user->getAuthIdentifier() . '|' . $user->getAuthPassword(), (string) config('app.key'));
    }
}
