<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\AdminShell\Http\Livewire\UserManager;
use GP247\Core\Models\AdminRole;
use GP247\Core\Models\AdminUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use GP247\Core\Tests\Feature\AdminShell\Support\InteractsWithAdminUser;
use GP247\Core\Tests\TestCase;

/**
 * E2E for the two-panel user manager (ADR-001/005/007): add/edit form left +
 * live list right, against the live schema (rolled back).
 *
 * @aidlc-unit admin-shell-rbac
 * @aidlc-story US-RBAC-003
 * @aidlc-adr ADR-001, ADR-005, ADR-007
 */
class UserManagerTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->identityConfirmed();
    }

    private const PASSWORD = 'Password123!';

    /**
     * Regression for a bug where UserManager::save() cleared form.password
     * before parent::save() ran validation, so the "required" rule always
     * failed even when a password was supplied.
     */
    public function test_creates_user_with_hashed_password_and_roles(): void
    {
        $this->asUser(administrator: true);
        $role = AdminRole::create(['name' => 'ZZ Role U', 'slug' => 'zz_role_u']);

        Livewire::test(UserManager::class)
            ->set('form.name', 'ZZ User')
            ->set('form.username', 'zzuser')
            ->set('form.email', 'zzuser@example.com')
            ->set('form.password', self::PASSWORD)
            ->set('form.roles', [(string) $role->id])
            ->call('save')
            ->assertHasNoErrors()
            ->assertNoRedirect();

        $user = AdminUser::where('username', 'zzuser')->first();
        $this->assertNotNull($user);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertTrue($user->roles->contains('id', $role->id));
    }

    public function test_validates_required_and_username_format(): void
    {
        $this->asUser(administrator: true);

        Livewire::test(UserManager::class)
            ->set('form.name', '')
            ->set('form.username', 'bad name')
            ->set('form.email', 'not-an-email')
            ->set('form.password', '')
            ->call('save')
            ->assertHasErrors(['form.username', 'form.email', 'form.password'])
            ->assertHasNoErrors('form.name');
    }

    public function test_choosing_administrator_keeps_only_that_role_and_clears_direct_permissions(): void
    {
        $this->asUser(administrator: true);
        $administrator = AdminRole::firstOrCreate(['slug' => 'administrator'], ['name' => 'ZZ administrator']);
        $editors = AdminRole::create(['name' => 'ZZ Editors U', 'slug' => 'zz_editors_u']);
        $perm = \GP247\Core\Models\AdminPermission::create(['name' => 'ZZ Direct', 'slug' => 'zz_direct', 'http_uri' => '']);

        Livewire::test(UserManager::class)
            ->set('form.username', 'zzpromoted')
            ->set('form.email', 'zzpromoted@example.com')
            ->set('form.password', self::PASSWORD)
            ->set('form.roles', [(string) $editors->id, (string) $administrator->id])
            ->set('form.permissions', [(string) $perm->id])
            ->call('save')
            ->assertHasNoErrors();

        $user = AdminUser::where('username', 'zzpromoted')->first();
        $this->assertSame([(int) $administrator->id], $user->roles->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertCount(0, $user->permissions);
    }

    public function test_an_empty_name_takes_the_username(): void
    {
        $this->asUser(administrator: true);

        $this->createAccount('ZzNoName', 'zznoname@example.com', name: '');

        $this->assertSame('ZzNoName', AdminUser::where('username', 'ZzNoName')->value('name'));
    }

    public function test_username_and_email_are_stored_as_typed(): void
    {
        $this->asUser(administrator: true);

        $this->createAccount('ZzMixedCase', 'ZzMixed.Case@Example.com');

        $user = AdminUser::where('email', 'ZzMixed.Case@Example.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('ZzMixedCase', $user->username);
        $this->assertSame('ZzMixed.Case@Example.com', $user->email);
    }

    public function test_username_and_email_duplicates_are_found_regardless_of_letter_case(): void
    {
        $this->asUser(administrator: true);
        $this->createAccount('ZzTaken', 'zztaken@example.com');

        Livewire::test(UserManager::class)
            ->set('form.username', 'zztaken')
            ->set('form.email', 'ZZTAKEN@EXAMPLE.COM')
            ->set('form.password', self::PASSWORD)
            ->call('save')
            ->assertHasErrors(['form.username', 'form.email']);
    }

    public function test_username_cannot_change_after_the_account_is_created(): void
    {
        $this->asUser(administrator: true);
        $this->createAccount('zzfixed', 'zzfixed@example.com');
        $user = AdminUser::where('username', 'zzfixed')->first();

        Livewire::test(UserManager::class, ['id' => $user->id])
            ->set('form.username', 'zzrenamed')
            ->set('form.name', 'ZZ Fixed renamed')
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $user->fresh();
        $this->assertSame('zzfixed', $fresh->username);
        $this->assertSame('ZZ Fixed renamed', $fresh->name);
    }

    public function test_an_email_longer_than_the_column_is_rejected(): void
    {
        $this->asUser(administrator: true);

        Livewire::test(UserManager::class)
            ->set('form.username', 'zzlongmail')
            ->set('form.email', str_repeat('a', 140) . '@example.com')
            ->set('form.password', self::PASSWORD)
            ->call('save')
            ->assertHasErrors('form.email');
    }

    /**
     * Create an account through the screen and assert it saved.
     */
    private function createAccount(string $username, string $email, string $name = 'ZZ Account'): void
    {
        Livewire::test(UserManager::class)
            ->set('form.name', $name)
            ->set('form.username', $username)
            ->set('form.email', $email)
            ->set('form.password', self::PASSWORD)
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_save_denied_for_view_all(): void
    {
        $this->asUser(viewAll: true);

        $component = Livewire::test(UserManager::class)
            ->set('form.name', 'ZZ User')
            ->set('form.username', 'zzuser')
            ->set('form.email', 'zzuser@example.com')
            ->set('form.password', self::PASSWORD);

        $this->assertDenied(fn () => $component->call('save'));
        $this->assertFalse(AdminUser::where('username', 'zzuser')->exists());
    }
}
