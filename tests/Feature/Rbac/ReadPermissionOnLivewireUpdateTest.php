<?php

namespace GP247\Core\Tests\Feature\Rbac;

use GP247\Core\Models\AdminCustomField;
use GP247\Core\Models\AdminPermission;
use GP247\Core\Models\AdminUser;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/**
 * Staff whose permission names one screen for reading ("GET::<screen>") can use that screen
 * after it opened: search, sort and page through it. Reading never turns into writing.
 *
 * Each case opens the real page, then sends the state that page carries to the Livewire
 * update endpoint over HTTP, so the page's middleware runs again as it does in a browser.
 *
 * @aidlc-unit rbac
 * @aidlc-story US-RBAC-001
 * @aidlc-adr admin-shell-rbac_rbac-livewire-authorization
 */
class ReadPermissionOnLivewireUpdateTest extends TestCase
{
    use DatabaseTransactions;

    private const KEPT = 'zz_read_update_kept';
    private const OTHER = 'zz_read_update_other';

    private AdminCustomField $field;

    protected function setUp(): void
    {
        parent::setUp();
        $this->field = $this->customField(self::KEPT);
        $this->customField(self::OTHER);
    }

    public function test_staff_who_may_only_read_a_screen_can_search_it(): void
    {
        $staff = $this->staff('GET::' . $this->screen());
        $snapshot = $this->open($staff, $this->screen());

        $response = $this->update($staff, $snapshot, updates: ['keyword' => self::KEPT]);

        $this->assertSame(200, $response->getStatusCode(), 'sent to ' . $response->headers->get('Location'));
        $this->assertStringContainsString(self::KEPT, (string) $response->getContent());
        $this->assertStringNotContainsString(self::OTHER, (string) $response->getContent());
    }

    public function test_staff_who_may_only_read_a_record_screen_can_keep_using_it(): void
    {
        $staff = $this->staff('GET::' . $this->screen() . '/edit/{id}');
        $snapshot = $this->open($staff, $this->screen() . '/edit/' . $this->field->id);

        $response = $this->update($staff, $snapshot, updates: ['form.option' => 'select']);

        $this->assertSame(200, $response->getStatusCode(), 'sent to ' . $response->headers->get('Location'));
    }

    public function test_staff_who_may_only_read_a_screen_still_cannot_delete_from_it(): void
    {
        $staff = $this->staff('GET::' . $this->screen());
        $snapshot = $this->open($staff, $this->screen());

        $response = $this->update($staff, $snapshot, calls: [['delete', [$this->field->id]]]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertTrue(AdminCustomField::whereKey($this->field->id)->exists());
    }

    public function test_staff_who_may_only_read_a_record_still_cannot_save_it(): void
    {
        $staff = $this->staff('GET::' . $this->screen() . '/edit/{id}');
        $snapshot = $this->open($staff, $this->screen() . '/edit/' . $this->field->id);

        $response = $this->update($staff, $snapshot, updates: ['form.name' => 'ZZ changed'], calls: [['save', []]]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('ZZ ' . self::KEPT, AdminCustomField::findOrFail($this->field->id)->name);
    }

    public function test_an_open_screen_stops_answering_once_its_permission_is_taken_away(): void
    {
        $staff = $this->staff('GET::' . $this->screen());
        $snapshot = $this->open($staff, $this->screen());
        $staff->permissions->first()->forceFill(['http_uri' => 'GET::' . GP247_ADMIN_PREFIX . '/role'])->save();

        $response = $this->update($staff, $snapshot, updates: ['keyword' => self::KEPT]);

        $response->assertRedirect(gp247_route_admin('admin.deny'));
    }

    /**
     * Open a page and return the state of the component that fills it.
     *
     * @return string The snapshot exactly as the page carries it.
     */
    private function open(AdminUser $user, string $path): string
    {
        $this->nextRequest($user);
        $html = (string) $this->get('/' . $path)->assertOk()->getContent();
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
        foreach ($found[1] as $encoded) {
            $snapshot = htmlspecialchars_decode($encoded, ENT_QUOTES);
            if (array_key_exists('gp247AuthUri', json_decode($snapshot, true)['data'] ?? [])) {
                return $snapshot;
            }
        }
        $this->fail("No admin component on $path");
    }

    /**
     * Send one update of an open page, as the browser does.
     *
     * @param array<string, mixed> $updates
     * @param list<array{0: string, 1: list<mixed>}> $calls
     */
    private function update(AdminUser $user, string $snapshot, array $updates = [], array $calls = []): TestResponse
    {
        $this->nextRequest($user);

        return $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => array_map(fn (array $c) => ['method' => $c[0], 'params' => $c[1], 'metadata' => []], $calls),
        ]]], ['X-Livewire' => '1']);
    }

    /** Load the account and its permissions again, as every new request does. */
    private function nextRequest(AdminUser $user): void
    {
        AdminUser::flushRequestCache();
        Auth::guard('admin')->setUser(AdminUser::findOrFail($user->id));
    }

    private function screen(): string
    {
        return GP247_ADMIN_PREFIX . '/custom_field';
    }

    private function customField(string $code): AdminCustomField
    {
        return AdminCustomField::create([
            'type' => 'admin_custom_field', 'code' => $code, 'name' => 'ZZ ' . $code,
            'option' => 'text', 'default' => '', 'required' => 0, 'status' => 1,
        ]);
    }

    private function staff(string $httpUri): AdminUser
    {
        $permission = AdminPermission::create([
            'name' => 'ZZ Read on update', 'slug' => 'zz.read.update', 'http_uri' => $httpUri,
        ]);
        $user = AdminUser::create([
            'username' => 'zz_read_update_staff', 'name' => 'ZZ Read update staff', 'email' => 'zz_read_update@example.com',
            'password' => bcrypt('Secret#12345'), 'status' => 1,
        ]);
        $user->permissions()->sync([$permission->id]);

        return $user;
    }
}
