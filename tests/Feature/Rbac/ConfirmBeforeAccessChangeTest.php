<?php

namespace GP247\Core\Tests\Feature\Rbac;

use GP247\Core\AdminShell\Http\Livewire\EmailSettingsForm;
use GP247\Core\AdminShell\Http\Livewire\RoleManager;
use GP247\Core\AdminShell\Http\Livewire\UserManager;
use GP247\Core\Models\AdminConfig;
use GP247\Core\Models\AdminLog;
use GP247\Core\Models\AdminRole;
use GP247\Core\Models\AdminUser;
use GP247\Core\PersonalData\Application\ErasureStepUp;
use GP247\Core\Support\StepUp\AccessStepUp;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * An administrator types their password again before a change of who gets into the admin area:
 * accounts, the administrator role, and the mail server that carries password reset links.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-confirm-password-before-access-change
 * @aidlc-adr personal-data-registry_shared-step-up
 */
class ConfirmBeforeAccessChangeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    private const PASSWORD = 'Mine-Pass-2026!';

    private AdminUser $me;

    protected function setUp(): void
    {
        parent::setUp();
        $this->me = AdminUser::create(['id' => 'AU-CONFIRM-ME', 'username' => 'zz-confirm-me', 'name' => 'Me', 'email' => 'zz-me@example.com', 'password' => Hash::make(self::PASSWORD), 'status' => 1]);
        auth('admin')->setUser($this->me);
        $this->asUser(administrator: true);
        RateLimiter::clear('access-step-up:' . $this->me->id);
    }

    /**
     * @return \Livewire\Features\SupportTesting\Testable The account form, filled in.
     */
    private function newAccount(string $username = 'zz_new')
    {
        return Livewire::test(UserManager::class)
            ->set('form.username', $username)->set('form.email', $username . '@example.com')->set('form.password', 'Password123!');
    }

    public function test_a_new_account_is_saved_only_after_the_password_is_typed_and_the_form_is_kept(): void
    {
        $form = $this->newAccount()->call('save')
            ->assertHasNoErrors()->assertSet('stepUpOpen', true)->assertSeeHtml('data-testid="access-step-up-dialog"')
            ->assertSet('form.username', 'zz_new')->assertSet('form.password', 'Password123!');
        $this->assertFalse(AdminUser::where('username', 'zz_new')->exists());

        $form->set('stepUpPassword', 'wrong')->call('confirmStepUp')->assertSet('stepUpOpen', true)->assertSet('stepUpPassword', '');
        $this->assertFalse(AdminUser::where('username', 'zz_new')->exists());

        $form->set('stepUpPassword', self::PASSWORD)->call('confirmStepUp')->assertHasNoErrors()->assertSet('stepUpOpen', false)->assertSet('form.password', '');
        $this->assertTrue(Hash::check('Password123!', (string) AdminUser::where('username', 'zz_new')->value('password')));
    }

    public function test_closing_the_box_saves_nothing_and_keeps_the_form(): void
    {
        $this->newAccount()->call('save')->call('cancelStepUp')->assertSet('stepUpOpen', false)->assertSet('form.username', 'zz_new')->assertSet('form.password', 'Password123!');

        $this->assertFalse(AdminUser::where('username', 'zz_new')->exists());
    }

    public function test_a_form_with_an_error_is_corrected_before_any_password_is_asked(): void
    {
        Livewire::test(UserManager::class)->set('form.username', 'bad name')->call('save')->assertHasErrors(['form.username'])->assertSet('stepUpOpen', false);
    }

    public function test_one_answer_covers_the_three_screens_for_five_minutes(): void
    {
        $this->newAccount()->call('save')->set('stepUpPassword', self::PASSWORD)->call('confirmStepUp');

        $this->newAccount('zz_second')->call('save')->assertSet('stepUpOpen', false);
        $this->assertTrue(AdminUser::where('username', 'zz_second')->exists());
        Livewire::test(EmailSettingsForm::class)->set('values.smtp_name', 'ZZ Shop')->call('save')->assertSet('stepUpOpen', false);
        $this->assertFalse(ErasureStepUp::admin()->isFresh(), 'erasing a customer asks on its own');

        $this->travel(AccessStepUp::SECONDS + 1)->seconds();
        $this->newAccount('zz_third')->call('save')->assertSet('stepUpOpen', true);
        $this->assertFalse(AdminUser::where('username', 'zz_third')->exists());
    }

    public function test_the_administrator_role_asks_and_another_role_does_not(): void
    {
        $administrator = AdminRole::firstOrCreate(['slug' => 'administrator'], ['name' => 'Administrator']);
        $other = AdminUser::create(['id' => 'AU-CONFIRM-OTHER', 'username' => 'zz-other', 'name' => 'Other', 'email' => 'zz-other@example.com', 'password' => 'x', 'status' => 1]);
        $members = $administrator->administrators()->pluck('id')->map(fn ($id) => (string) $id)->all();

        Livewire::test(RoleManager::class, ['id' => $administrator->id])
            ->set('form.administrators', array_merge($members, [(string) $other->id]))->call('save')->assertSet('stepUpOpen', true);
        $this->assertFalse($administrator->administrators()->where('id', $other->id)->exists());

        Livewire::test(RoleManager::class)->set('form.name', 'ZZ Editors')->set('form.slug', 'zz_editors_confirm')->call('save')->assertSet('stepUpOpen', false);
        $this->assertTrue(AdminRole::where('slug', 'zz_editors_confirm')->exists());
    }

    public function test_the_mail_server_is_not_changed_before_the_password_is_typed(): void
    {
        $value = fn () => AdminConfig::where('store_id', (string) GP247_STORE_ID_ROOT)->where('key', 'smtp_host')->first()?->value;
        $before = $value();

        $form = Livewire::test(EmailSettingsForm::class)->set('smtpMode', true)->set('values.smtp_host', 'smtp-new.example.com')->set('values.smtp_password', 'pw')->call('save')->assertSet('stepUpOpen', true);
        $this->assertSame($before, $value());

        $form->set('stepUpPassword', self::PASSWORD)->call('confirmStepUp')->assertHasNoErrors();
        $this->assertSame('smtp-new.example.com', $value());
    }

    public function test_an_open_session_cannot_give_the_account_another_password_or_email(): void
    {
        $this->me->roles()->sync([AdminRole::firstOrCreate(['slug' => 'administrator'], ['name' => 'Administrator'])->id]);
        $save = fn (array $change) => $this->post(route('admin.post_setting'), $change + ['name' => 'Me', 'avatar' => '', 'email' => 'zz-me@example.com', 'password' => '', 'password_confirmation' => '', 'current_password' => '']);
        $new = ['password' => 'Taken-Over-2026!', 'password_confirmation' => 'Taken-Over-2026!'];

        $save($new)->assertSessionHasErrors('current_password');
        $save($new + ['current_password' => 'guess'])->assertSessionHasErrors('current_password');
        $save(['email' => 'zz-taken@example.com'])->assertSessionHasErrors('current_password');
        $this->assertNull(old('password'));
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $this->me->fresh()->password));
        $this->assertSame('zz-me@example.com', $this->me->fresh()->email);

        $save(['name' => 'Me again'])->assertSessionHasNoErrors();
        $save(['email' => 'zz-me2@example.com', 'current_password' => self::PASSWORD] + $new)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Taken-Over-2026!', (string) $this->me->fresh()->password));
        $this->assertSame(['Me again' => false, 'zz-me2@example.com' => true], ['Me again' => $this->me->fresh()->name === 'Me again', 'zz-me2@example.com' => $this->me->fresh()->email === 'zz-me2@example.com']);
    }

    public function test_guessing_the_current_password_is_limited_and_an_older_copy_of_the_form_says_why(): void
    {
        $post = fn (array $with) => $this->post(route('admin.post_setting'), $with + ['name' => 'Me', 'avatar' => '', 'password' => 'Taken-Over-2026!', 'password_confirmation' => 'Taken-Over-2026!']);
        $post([])->assertSessionHasErrors('password');
        for ($i = 0; $i < 5; $i++) {
            $post(['current_password' => 'guess' . $i]);
        }

        $post(['current_password' => self::PASSWORD])->assertSessionHasErrors('current_password');
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $this->me->fresh()->password));
    }

    public function test_a_site_with_its_own_older_copy_of_the_view_is_told_why_nothing_is_saved(): void
    {
        $dir = sys_get_temp_dir() . '/zz-old-admin-views-' . getmypid();
        @mkdir($dir . '/livewire', 0777, true);
        file_put_contents($dir . '/livewire/user-manager.blade.php', '<div>old copy</div>');
        app('view')->prependNamespace('gp247-admin', $dir);
        try {
            $this->newAccount()->call('save')->assertSet('stepUpOpen', false)->assertDispatched('notify');
        } finally {
            unlink($dir . '/livewire/user-manager.blade.php');
            rmdir($dir . '/livewire');
            rmdir($dir);
        }
        $this->assertFalse(AdminUser::where('username', 'zz_new')->exists());
    }

    public function test_every_answer_is_logged_without_the_password_and_wrong_ones_are_limited(): void
    {
        $form = $this->newAccount()->call('save');
        for ($i = 0; $i < 5; $i++) {
            $form->set('stepUpPassword', 'wrong-secret')->call('confirmStepUp');
        }
        $form->set('stepUpPassword', self::PASSWORD)->call('confirmStepUp')->assertSet('stepUpOpen', true);

        $this->assertFalse(AdminUser::where('username', 'zz_new')->exists());
        $rows = AdminLog::where('method', 'ACCESS')->where('user_id', $this->me->id)->get();
        $this->assertGreaterThanOrEqual(6, $rows->count());
        $this->assertStringNotContainsString('wrong-secret', $rows->pluck('input')->implode(' '));
        $this->assertStringNotContainsString(self::PASSWORD, $rows->pluck('input')->implode(' '));
    }
}
