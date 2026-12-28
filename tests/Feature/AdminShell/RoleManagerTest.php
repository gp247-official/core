<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\AdminShell\Http\Livewire\RoleManager;
use GP247\Core\Models\AdminPermission;
use GP247\Core\Models\AdminRole;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use GP247\Core\Tests\Feature\AdminShell\Support\InteractsWithAdminUser;
use GP247\Core\Tests\TestCase;

/**
 * Feature tests for the two-panel role manager (the single routed role screen after
 * the TailAdmin cutover). Ported from the retired RoleForm/RoleList components:
 * authorization, validation, permission pivot sync, listing, delete, and the
 * built-in role guard (GP247_GUARD_ROLES), against the live schema (rolled back).
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-RBAC-003
 * @aidlc-adr ADR-001, ADR-005, ADR-007
 */
class RoleManagerTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->identityConfirmed();
    }

    public function test_creates_role_and_syncs_permissions(): void
    {
        $this->asUser(administrator: true);
        $perm = AdminPermission::create(['name' => 'ZZ Perm', 'slug' => 'zz_perm', 'http_uri' => '']);

        Livewire::test(RoleManager::class)
            ->set('form.name', 'ZZ Role')
            ->set('form.slug', 'zz_role')
            ->set('form.permissions', [(string) $perm->id])
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $role = AdminRole::where('slug', 'zz_role')->first();
        $this->assertNotNull($role);
        $this->assertTrue($role->permissions->contains('id', $perm->id));
    }

    public function test_validates_required_and_slug_format(): void
    {
        $this->asUser(administrator: true);

        Livewire::test(RoleManager::class)
            ->set('form.name', '')
            ->set('form.slug', 'bad slug')
            ->call('save')
            ->assertHasErrors(['form.name', 'form.slug']);
    }

    public function test_save_denied_for_view_all(): void
    {
        $this->asUser(viewAll: true);

        $component = Livewire::test(RoleManager::class)
            ->set('form.name', 'ZZ Role')
            ->set('form.slug', 'zz_role');

        $this->assertDenied(fn () => $component->call('save'));
        $this->assertFalse(AdminRole::where('slug', 'zz_role')->exists());
    }

    public function test_lists_roles_for_authorized_user(): void
    {
        $this->asUser(slugs: ['admin_role']);
        $role = AdminRole::create(['name' => 'ZZ Listed', 'slug' => 'zz_listed']);

        Livewire::test(RoleManager::class)->assertSee($role->name);
    }

    public function test_single_delete_removes_role(): void
    {
        $this->asUser(administrator: true);
        $role = AdminRole::create(['name' => 'ZZ Del', 'slug' => 'zz_del']);

        Livewire::test(RoleManager::class)->call('delete', $role->id);

        $this->assertFalse(AdminRole::where('id', $role->id)->exists());
    }

    public function test_deleting_a_built_in_role_is_refused_with_a_reason(): void
    {
        $this->asUser(administrator: true);
        $viewAll = $this->builtIn('view.all');

        Livewire::test(RoleManager::class)
            ->call('delete', $viewAll->id)
            ->assertDispatched('notify', type: 'error')
            ->assertNotDispatched('notify', type: 'success');

        $this->assertTrue(AdminRole::where('id', $viewAll->id)->exists());
    }

    public function test_a_built_in_role_cannot_be_deleted_through_the_model(): void
    {
        $administrator = $this->builtIn('administrator');

        $administrator->delete();

        $this->assertTrue(AdminRole::where('id', $administrator->id)->exists());
    }

    public function test_a_built_in_role_keeps_its_slug_while_name_permissions_and_members_change(): void
    {
        $this->asUser(administrator: true);
        $viewAll = $this->builtIn('view.all');
        $perm = AdminPermission::create(['name' => 'ZZ Perm B', 'slug' => 'zz_perm_b', 'http_uri' => '']);

        Livewire::test(RoleManager::class, ['id' => $viewAll->id])
            ->assertSet('editingId', (string) $viewAll->id)
            ->set('form.name', 'ZZ Read only staff')
            ->set('form.slug', 'zz.renamed')
            ->set('form.permissions', [(string) $perm->id])
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $viewAll->fresh();
        $this->assertSame('view.all', $fresh->slug);
        $this->assertSame('ZZ Read only staff', $fresh->name);
        $this->assertTrue($fresh->permissions->contains('id', $perm->id));
    }

    public function test_slug_is_saved_in_lower_case(): void
    {
        $this->asUser(administrator: true);

        Livewire::test(RoleManager::class)
            ->set('form.name', 'ZZ Upper')
            ->set('form.slug', 'ZZ.Upper-Role_1')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('zz.upper-role_1', AdminRole::where('name', 'ZZ Upper')->value('slug'));
    }

    public function test_slug_takes_one_to_fifty_lower_case_letters_digits_dots_dashes_or_underscores(): void
    {
        $this->asUser(administrator: true);

        Livewire::test(RoleManager::class)
            ->set('form.name', 'ZZ One char')
            ->set('form.slug', 'q')
            ->call('save')
            ->assertHasNoErrors();

        foreach ([str_repeat('a', 51), 'zz/role', 'zz role', 'zz+role'] as $bad) {
            Livewire::test(RoleManager::class)
                ->set('form.name', 'ZZ Bad ' . md5($bad))
                ->set('form.slug', $bad)
                ->call('save')
                ->assertHasErrors('form.slug');
        }
    }

    public function test_an_unchanged_legacy_slug_with_capitals_is_kept_when_the_name_changes(): void
    {
        $this->asUser(administrator: true);
        $role = AdminRole::create(['name' => 'ZZ Legacy', 'slug' => 'ZZ_Legacy_Role']);

        Livewire::test(RoleManager::class, ['id' => $role->id])
            ->set('form.name', 'ZZ Legacy renamed')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('ZZ_Legacy_Role', $role->fresh()->slug);
    }

    /**
     * The built-in role with this slug (seeded on install; created inside the rolled-back
     * transaction when the test database lacks it).
     */
    private function builtIn(string $slug): AdminRole
    {
        return AdminRole::firstOrCreate(['slug' => $slug], ['name' => 'ZZ ' . $slug]);
    }

    public function test_delete_denied_for_view_all(): void
    {
        $this->asUser(viewAll: true);
        $role = AdminRole::create(['name' => 'ZZ Keep', 'slug' => 'zz_keep']);

        $component = Livewire::test(RoleManager::class);

        $this->assertDenied(fn () => $component->call('delete', $role->id));
        $this->assertTrue(AdminRole::where('id', $role->id)->exists());
    }
}
