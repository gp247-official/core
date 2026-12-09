<?php

namespace GP247\Core\Tests\Feature\Rbac;

use GP247\Core\Middleware\Authenticate;
use GP247\Core\Models\AdminPermission;
use GP247\Core\Models\AdminUser;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;

/**
 * Locking an account or changing its permissions takes effect on the next request of a
 * session that is already open: the locked account is signed out without having to log
 * in again, and granted or revoked permissions apply at once.
 *
 * Each "next request" reloads the signed-in account from the database, as a new PHP
 * request does; the test keeps one process, so it also proves no permission answer is
 * cached from one request to the next.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-001
 * @aidlc-adr admin-shell-rbac_rbac-management-administrator-only
 */
class AdminSessionRevalidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_locked_account_is_signed_out_on_its_next_request(): void
    {
        $staff = $this->staff("GET::{$this->prefix()}/role");
        $this->actingAs($staff, 'admin');
        $this->get($this->roleScreen())->assertOk();

        $staff->forceFill(['status' => 0])->save();
        $this->nextRequest($staff);

        $this->get($this->roleScreen())->assertRedirect();
        $this->assertGuest('admin');
    }

    public function test_a_locked_account_is_also_signed_out_on_its_next_livewire_update(): void
    {
        // Livewire re-runs the page middleware on every update request.
        $this->assertContains(Authenticate::class, app(PersistentMiddleware::class)->getPersistentMiddleware());

        $staff = $this->staff("GET::{$this->prefix()}/role");
        $staff->forceFill(['status' => 0])->save();
        $this->actingAs(AdminUser::findOrFail($staff->id), 'admin');

        $update = Request::create('/livewire/update', 'POST', [], [], [], ['HTTP_X_LIVEWIRE' => '1']);
        $update->setLaravelSession($this->app['session']->driver());
        $response = app(Authenticate::class)->handle($update, fn () => response('action ran'));

        $this->assertNotSame('action ran', $response->getContent());
        $this->assertGuest('admin');
    }

    public function test_granted_and_revoked_permissions_apply_on_the_next_request(): void
    {
        $staff = $this->staff('');
        $this->actingAs($staff, 'admin');
        $permission = $staff->permissions->first();

        $this->assertNotSame(200, $this->get($this->roleScreen())->getStatusCode());

        $permission->forceFill(['http_uri' => "GET::{$this->prefix()}/role"])->save();
        $this->nextRequest($staff);
        $this->get($this->roleScreen())->assertOk();

        $permission->forceFill(['http_uri' => ''])->save();
        $this->nextRequest($staff);
        $this->assertNotSame(200, $this->get($this->roleScreen())->getStatusCode());
    }

    /**
     * Load the signed-in account again, as the session guard does on every new request.
     */
    private function nextRequest(AdminUser $user): void
    {
        Auth::guard('admin')->setUser(AdminUser::findOrFail($user->id));
    }

    private function staff(string $httpUri): AdminUser
    {
        $permission = AdminPermission::create([
            'name' => 'ZZ Session revalidation',
            'slug' => 'zz.session.revalidation',
            'http_uri' => $httpUri,
        ]);
        $user = AdminUser::create([
            'username' => 'zz_session_staff',
            'name' => 'ZZ Session staff',
            'email' => 'zz_session_staff@example.com',
            'password' => bcrypt('Secret#12345'),
            'status' => 1,
        ]);
        $user->permissions()->sync([$permission->id]);

        return AdminUser::with(['roles', 'permissions'])->find($user->id);
    }

    private function roleScreen(): string
    {
        return '/' . $this->prefix() . '/role';
    }

    private function prefix(): string
    {
        return defined('GP247_ADMIN_PREFIX') ? GP247_ADMIN_PREFIX : 'gp247_admin';
    }
}
