<?php

namespace GP247\Core\Tests\Feature\Rbac;

use GP247\Core\AdminShell\Http\Livewire\PermissionManager;
use GP247\Core\AdminShell\Http\Livewire\RoleManager;
use GP247\Core\AdminShell\Http\Livewire\UserManager;
use GP247\Core\Models\AdminPermission;
use GP247\Core\Models\AdminRole;
use GP247\Core\Models\AdminUser;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * Only an administrator may change roles, permissions and admin accounts. Staff who were
 * granted these screens (even with a write http_uri) can look but not save or delete,
 * so nobody can grant themselves more power. Administrators cannot demote themselves,
 * and the built-in root account stays an active administrator that only it can edit.
 *
 * Real accounts signed in on the `admin` guard, against the test schema (rolled back).
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-management-administrator-only
 * @aidlc-adr admin-shell-rbac_rbac-management-administrator-only
 */
class RbacManagementAdministratorOnlyTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    public function test_staff_with_write_access_can_open_the_role_screen_but_cannot_save_or_delete(): void
    {
        $this->actingAs($this->staff(), 'admin');
        $victim = AdminRole::create(['name' => 'ZZ Victim role', 'slug' => 'zz.victim.role']);

        $component = Livewire::test(RoleManager::class)->assertSee('ZZ Victim role');

        $component->set('form.name', 'ZZ Everything')->set('form.slug', 'zz.everything');
        $this->assertDenied(fn () => $component->call('save'));
        $this->assertDenied(fn () => $component->call('delete', $victim->id));

        $this->assertFalse(AdminRole::where('slug', 'zz.everything')->exists());
        $this->assertTrue(AdminRole::where('id', $victim->id)->exists());
    }

    public function test_staff_cannot_widen_a_permission_they_hold(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff, 'admin');
        $held = $staff->permissions->first();

        $component = Livewire::test(PermissionManager::class, ['id' => $held->id])
            ->set('form.http_uri', ['ANY::' . $this->prefix() . '/*']);

        $this->assertDenied(fn () => $component->call('save'));
        $this->assertStringNotContainsString('ANY::' . $this->prefix() . '/*,', $held->fresh()->http_uri . ',');
    }

    public function test_staff_cannot_create_or_edit_admin_accounts(): void
    {
        $this->actingAs($this->staff(), 'admin');
        $colleague = $this->account('zz_colleague');
        $oldHash = $colleague->password;

        $component = Livewire::test(UserManager::class, ['id' => $colleague->id])
            ->set('form.password', 'N3w-Passw0rd!x')
            ->set('form.roles', [(string) $this->role('administrator')->id]);
        $this->assertDenied(fn () => $component->call('save'));

        $this->assertSame($oldHash, $colleague->fresh()->password);
        $this->assertFalse($colleague->fresh()->isAdministrator());
    }

    public function test_view_all_still_reads_the_three_screens(): void
    {
        $this->actingAs($this->account('zz_viewer', roles: [$this->role('view.all')]), 'admin');

        Livewire::test(RoleManager::class)->assertOk();
        Livewire::test(PermissionManager::class)->assertOk();
        Livewire::test(UserManager::class)->assertOk();
    }

    public function test_an_administrator_cannot_remove_themselves_from_the_administrator_role(): void
    {
        $admin = $this->account('zz_admin_self', roles: [$this->role('administrator')]);
        $this->actingAs($admin, 'admin');
        $role = $this->role('administrator');
        $others = $role->administrators()->where('id', '!=', $admin->id)->pluck('id')->map(fn ($i) => (string) $i)->all();

        Livewire::test(RoleManager::class, ['id' => $role->id])
            ->set('form.administrators', $others)
            ->call('save')
            ->assertHasErrors(['form.administrators']);

        $this->assertTrue($admin->fresh()->isAdministrator());
    }

    public function test_the_root_account_stays_in_the_administrator_role(): void
    {
        $root = $this->root();
        $this->actingAs($this->account('zz_admin_two', roles: [$this->role('administrator')]), 'admin');
        $role = $this->role('administrator');
        $withoutRoot = $role->administrators()->where('id', '!=', $root->id)->pluck('id')->map(fn ($i) => (string) $i)->all();

        Livewire::test(RoleManager::class, ['id' => $role->id])
            ->set('form.administrators', $withoutRoot)
            ->call('save')
            ->assertHasErrors(['form.administrators']);

        $this->assertTrue($root->fresh()->isAdministrator());
    }

    public function test_another_administrator_cannot_open_or_change_the_root_account(): void
    {
        $root = $this->root();
        $this->actingAs($this->account('zz_admin_three', roles: [$this->role('administrator')]), 'admin');

        Livewire::test(UserManager::class, ['id' => $root->id])
            ->assertSet('editingId', null);
    }

    public function test_an_administrator_cannot_open_their_own_account_by_link(): void
    {
        $admin = $this->account('zz_admin_link', roles: [$this->role('administrator')]);
        $this->actingAs($admin, 'admin');

        Livewire::test(UserManager::class, ['id' => $admin->id])
            ->assertSet('editingId', null);
    }

    public function test_deleting_your_own_account_is_refused_with_a_reason(): void
    {
        $admin = $this->account('zz_admin_delete_self', roles: [$this->role('administrator')]);
        $this->actingAs($admin, 'admin');

        Livewire::test(UserManager::class)
            ->call('delete', $admin->id)
            ->assertDispatched('notify', type: 'error')
            ->assertNotDispatched('notify', type: 'success');

        $this->assertTrue(AdminUser::where('id', $admin->id)->exists());
    }

    public function test_a_protected_account_stays_protected_when_its_id_is_sent_in_another_letter_case(): void
    {
        $root = $this->root();
        $admin = $this->account('zz_admin_case', roles: [$this->role('administrator')]);
        $this->actingAs($admin, 'admin');

        Livewire::test(UserManager::class, ['id' => strtolower((string) $root->id)])
            ->assertSet('editingId', null);

        Livewire::test(UserManager::class)
            ->call('delete', strtolower((string) $admin->id) . ' ')
            ->assertDispatched('notify', type: 'error')
            ->assertNotDispatched('notify', type: 'success');

        $this->assertTrue(AdminUser::where('id', $admin->id)->exists());
    }

    public function test_an_administrator_can_still_manage_other_accounts_and_roles(): void
    {
        $this->actingAs($this->account('zz_admin_ok', roles: [$this->role('administrator')]), 'admin');
        $this->identityConfirmed();
        $colleague = $this->account('zz_colleague_ok');
        $role = AdminRole::create(['name' => 'ZZ Editors', 'slug' => 'zz.editors']);

        Livewire::test(UserManager::class, ['id' => $colleague->id])
            ->set('form.roles', [(string) $role->id])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($colleague->fresh()->roles->contains('id', $role->id));
    }

    /**
     * Staff account granted read and write http_uri on the three screens (no administrator role).
     */
    private function staff(): AdminUser
    {
        $p = $this->prefix();
        $permission = AdminPermission::create([
            'name' => 'ZZ RBAC screens write',
            'slug' => 'zz.rbac.screens.write',
            'http_uri' => "ANY::$p/role/*,ANY::$p/permission/*,ANY::$p/user/*",
        ]);

        return $this->account('zz_staff', permissions: [$permission]);
    }

    /**
     * @param array<int, AdminRole>       $roles
     * @param array<int, AdminPermission> $permissions
     */
    private function account(string $username, array $roles = [], array $permissions = []): AdminUser
    {
        $user = AdminUser::create([
            'username' => $username,
            'name' => $username,
            'email' => $username . '@example.com',
            'password' => bcrypt('Secret#12345'),
            'status' => 1,
        ]);
        $user->roles()->sync(array_map(fn (AdminRole $r) => $r->id, $roles));
        $user->permissions()->sync(array_map(fn (AdminPermission $p) => $p->id, $permissions));

        return AdminUser::with(['roles', 'permissions'])->find($user->id);
    }

    private function role(string $slug): AdminRole
    {
        return AdminRole::firstOrCreate(['slug' => $slug], ['name' => 'ZZ ' . $slug]);
    }

    /**
     * The built-in root account (GP247_GUARD_ADMIN) as an active administrator.
     */
    private function root(): AdminUser
    {
        $id = (string) ((array) GP247_GUARD_ADMIN)[0];
        $root = AdminUser::find($id) ?? AdminUser::create([
            'id' => $id,
            'username' => 'zz_root',
            'name' => 'ZZ Root',
            'email' => 'zz_root@example.com',
            'password' => bcrypt('Secret#12345'),
            'status' => 1,
        ]);
        $root->roles()->syncWithoutDetaching([$this->role('administrator')->id]);

        return $root->fresh();
    }

    private function prefix(): string
    {
        return defined('GP247_ADMIN_PREFIX') ? GP247_ADMIN_PREFIX : 'gp247_admin';
    }
}
