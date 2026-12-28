<?php

namespace GP247\Core\Tests\Feature\AdminShell;

use GP247\Core\AdminShell\Http\Livewire\WebsiteInfo;
use GP247\Core\Models\AdminStore;
use GP247\Core\Models\AdminStoreDescription;
use GP247\Core\Testing\InteractsWithAdminUser;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;

/**
 * What the database cannot hold is said at the field, and nothing is saved by halves.
 *
 * @aidlc-unit admin-shell
 * @aidlc-story US-admin-shell-website-info-limits, US-admin-shell-website-info-changed-only
 */
class WebsiteInfoLimitsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithAdminUser;

    private function store(): AdminStore
    {
        return AdminStore::findOrFail(GP247_STORE_ID_ROOT);
    }

    public function test_a_value_too_long_is_said_at_the_field_and_nothing_is_saved(): void
    {
        $this->asUser(administrator: true);
        AdminStore::whereKey(GP247_STORE_ID_ROOT)->update(['address' => 'ZZ before']);

        Livewire::test(WebsiteInfo::class)
            ->set('store.address', 'ZZ after')->set('store.phone', str_repeat('1', 21))
            ->call('save')->assertHasErrors(['store.phone'])->assertHasNoErrors(['store.address'])
            ->assertSeeHtml('data-testid="website-info-error-phone"');

        $this->assertSame('ZZ before', $this->store()->address);
    }

    public function test_a_long_text_of_one_language_stops_the_whole_save(): void
    {
        $this->asUser(administrator: true);
        AdminStore::whereKey(GP247_STORE_ID_ROOT)->update(['address' => 'ZZ before']);

        Livewire::test(WebsiteInfo::class)
            ->set('store.address', 'ZZ after')->set('desc.en.keyword', str_repeat('k', 201))
            ->call('save')->assertHasErrors(['desc.en.keyword']);

        $this->assertSame('ZZ before', $this->store()->address);
    }

    public function test_values_that_just_fit_are_saved(): void
    {
        $this->asUser(administrator: true);

        Livewire::test(WebsiteInfo::class)
            ->set('store.phone', str_repeat('1', 20))->set('desc.en.keyword', str_repeat('ữ', 200))
            ->call('save')->assertHasNoErrors();

        $this->assertSame(str_repeat('1', 20), $this->store()->phone);
        $this->assertSame(str_repeat('ữ', 200), AdminStoreDescription::where('store_id', GP247_STORE_ID_ROOT)->where('lang', 'en')->value('keyword'));
    }

    public function test_an_old_tab_does_not_put_back_what_somebody_else_changed(): void
    {
        $this->asUser(administrator: true);
        AdminStore::whereKey(GP247_STORE_ID_ROOT)->update(['phone' => '0900000001', 'address' => 'ZZ before']);
        AdminStoreDescription::where('store_id', GP247_STORE_ID_ROOT)->where('lang', 'en')->update(['name' => 'ZZ old', 'keyword' => 'zz old']);
        $oldTab = Livewire::test(WebsiteInfo::class);

        Livewire::test(WebsiteInfo::class)->set('store.phone', '0900000002')->set('desc.en.name', 'ZZ new')->call('save')->assertHasNoErrors();
        $oldTab->set('store.address', 'ZZ after')->set('desc.en.keyword', 'zz new')->call('save')->assertHasNoErrors();

        $this->assertSame(['0900000002', 'ZZ after'], [$this->store()->phone, $this->store()->address]);
        $text = AdminStoreDescription::where('store_id', GP247_STORE_ID_ROOT)->where('lang', 'en')->first();
        $this->assertSame(['ZZ new', 'zz new'], [$text->name, $text->keyword]);

        // The same tab saves again, and may clear a field.
        $oldTab->set('store.address', '')->call('save')->assertHasNoErrors();
        $this->assertSame(['0900000002', ''], [$this->store()->phone, (string) $this->store()->address]);
    }

    public function test_a_new_email_must_be_one_but_an_old_one_blocks_nothing(): void
    {
        $this->asUser(administrator: true);
        AdminStore::whereKey(GP247_STORE_ID_ROOT)->update(['email' => 'old value']);

        Livewire::test(WebsiteInfo::class)->set('store.address', 'ZZ kept old mail')->call('save')->assertHasNoErrors();
        $this->assertSame('ZZ kept old mail', $this->store()->address);

        Livewire::test(WebsiteInfo::class)->set('store.email', 'not-an-address')->call('save')->assertHasErrors(['store.email']);
        $this->assertSame('old value', $this->store()->email);
    }
}
