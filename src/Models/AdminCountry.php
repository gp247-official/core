<?php
namespace GP247\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Cache;

class AdminCountry extends Model
{
    use \GP247\Core\Models\ModelTrait;

    public $table = GP247_DB_PREFIX.'admin_country';
    protected $connection = GP247_DB_CONNECTION;
    public $timestamps               = false;
    private static $getListCountries = null;
    private static $getCodeAll = null;

    public static function getListAll()
    {
        if (self::$getListCountries === null) {
            self::$getListCountries = self::get()->keyBy('code');
        }
        return self::$getListCountries;
    }

    /**
     * Country names keyed by code, cached when the admin turned on the country cache.
     *
     * WHY Cache::remember: a has() then get() pair returns null when the key expires between
     * the two calls, and costs one more query on the `database` cache driver.
     *
     * @return array<string, string>
     *
     * @aidlc-unit admin-shell
     * @aidlc-story US-AUI-cache-config-hardening
     * @aidlc-adr admin-shell_cache-config-hardening
     */
    public static function getCodeAll()
    {
        $build = static function (): array {
            if (self::$getCodeAll === null) {
                self::$getCodeAll = self::pluck('name', 'code')->all();
            }
            return self::$getCodeAll;
        };
        if (gp247_config_global('cache_status') && gp247_config_global('cache_country')) {
            return Cache::remember('cache_country', (int) (gp247_config_global('cache_time') ?: 600), $build);
        }
        return $build();
    }

    /**
     * Forget the per-process memo of countries (RuntimeState, before each queued job).
     *
     * @return void
     *
     * @aidlc-unit compat-foundation
     * @aidlc-story US-CMP-worker-runtime-refresh
     * @aidlc-adr compat-foundation_worker-runtime-refresh
     */
    public static function forgetMemo(): void
    {
        self::$getListCountries = null;
        self::$getCodeAll = null;
    }
}
