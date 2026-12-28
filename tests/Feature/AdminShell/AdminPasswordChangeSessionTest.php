<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\Models\AdminUser;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

/**
 * A changed administrator password signs every other browser out and kills the reset link sent
 * earlier, whoever changes it; "forgot password" of the admin area does not tell who has an account.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-CMP-password-change-ends-sessions, US-CMP-account-probe-protection
 * @aidlc-adr compat-foundation_password-session-mark
 */
class AdminPasswordChangeSessionTest extends TestCase
{
    use DatabaseTransactions;

    private function makeAdmin(): AdminUser
    {
        $name = 'zzpwd' . uniqid();

        return AdminUser::create(['username' => $name, 'password' => gp247_password_hash('Secret#123'), 'name' => 'ZZ', 'email' => $name . '@example.test', 'status' => 1])->fresh();
    }

    private function resets(string $email): int
    {
        return DB::connection(GP247_DB_CONNECTION)->table(GP247_DB_PREFIX . 'admin_password_resets')->where('email', $email)->count();
    }

    private function signIn(AdminUser $admin): void
    {
        $this->post(route('admin.post_login'), ['username' => $admin->username, 'password' => 'Secret#123']);
        $this->assertTrue(Auth::guard('admin')->check());
    }

    public function test_a_password_reset_from_the_command_line_ends_the_open_session_and_the_reset_link(): void
    {
        $admin = $this->makeAdmin();
        $this->signIn($admin);
        Password::broker('admin_password')->createToken($admin);
        Auth::forgetGuards();

        $this->artisan('gp247:admin-password', ['username' => $admin->username, '--password' => 'New#Secret456', '--force' => 1])->assertExitCode(0);

        $this->assertSame(0, $this->resets($admin->email));
        Auth::forgetGuards();
        $this->get(route('admin.setting'))->assertRedirect(route('admin.login'));
    }

    public function test_the_browser_that_changes_the_password_stays_signed_in(): void
    {
        $admin = $this->makeAdmin();
        $this->signIn($admin);
        $token = $admin->fresh()->remember_token;

        $this->post(route('admin.post_setting'), ['name' => 'ZZ', 'avatar' => '', 'email' => $admin->email, 'current_password' => 'Secret#123', 'password' => 'New#Secret456', 'password_confirmation' => 'New#Secret456'])
            ->assertSessionHasNoErrors();

        $this->assertTrue(password_verify('New#Secret456', $admin->fresh()->password));
        $this->assertNotSame($token, $admin->fresh()->remember_token);
        Auth::forgetGuards();
        $this->get(route('admin.setting'))->assertOk();
    }

    public function test_a_session_from_before_the_update_stays_open(): void
    {
        $this->actingAs($this->makeAdmin(), 'admin');

        $this->get(route('admin.setting'))->assertOk();
        $this->get(route('admin.setting'))->assertOk();
    }

    public function test_forgot_password_answers_the_same_for_a_known_and_an_unknown_address(): void
    {
        $admin = $this->makeAdmin();

        $this->from('/x')->post(route('admin.post_forgot'), ['email' => $admin->email])->assertRedirect('/x')->assertSessionHasNoErrors();
        $text = session('status');
        $this->from('/x')->post(route('admin.post_forgot'), ['email' => 'zz-nobody@example.test'])->assertRedirect('/x')->assertSessionHasNoErrors();

        $this->assertNotEmpty($text);
        $this->assertSame($text, session('status'));
        $this->assertSame(1, $this->resets($admin->email));
    }

    public function test_the_sixth_forgot_request_of_a_minute_is_stopped(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->from('/x')->post(route('admin.post_forgot'), ['email' => "zz-$i@example.test"])->assertSessionHasNoErrors();
        }

        $this->from('/x')->post(route('admin.post_forgot'), ['email' => 'zz-6@example.test'])->assertRedirect('/x')->assertSessionHasErrors('email');
    }
}
