<?php

namespace GP247\Core\Tests\Feature\Compat;

use GP247\Core\Database\Seeders\DataLocaleSeeder;
use GP247\Core\Models\AdminCountry;
use GP247\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\DatabaseTransactions;

/**
 * The country list is complete, and seeding it again changes nothing the site already has.
 *
 * @aidlc-unit compat-foundation
 * @aidlc-story US-CMP-country-list-complete
 */
class CountryListTest extends TestCase
{
    use DatabaseTransactions;

    public function test_missing_countries_are_added_and_existing_rows_are_kept(): void
    {
        AdminCountry::whereIn('code', ['AF', 'CD', 'YT', 'ZR'])->delete();
        AdminCountry::where('code', 'VN')->update(['name' => 'ZZ renamed']);
        AdminCountry::insert(['code' => 'ZR', 'name' => 'Zaire']);

        (new DataLocaleSeeder)->run();

        foreach (['AF', 'AS', 'AX', 'BL', 'BQ', 'CD', 'CW', 'GG', 'MF', 'SX', 'TL', 'VI', 'YT', 'ZR'] as $code) {
            $this->assertSame(1, AdminCountry::where('code', $code)->count(), $code);
        }
        $this->assertSame('ZZ renamed', AdminCountry::where('code', 'VN')->value('name'));
    }

    public function test_a_new_site_gets_only_codes_in_use(): void
    {
        $source = (string) file_get_contents((string) (new \ReflectionClass(DataLocaleSeeder::class))->getFileName());
        preg_match_all("/'code' => '([A-Z]{2})'/", $source, $codes);

        $this->assertSame($codes[1], array_unique($codes[1]));
        $this->assertSame([], array_intersect($codes[1], ['AN', 'DS', 'FX', 'GK', 'TP', 'TY', 'ZR']));
        $this->assertGreaterThanOrEqual(249, count($codes[1]));
    }
}
