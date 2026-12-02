<?php
namespace GP247\Core\Models;

use Illuminate\Database\Eloquent\Model;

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
     * Country names keyed by code, cached when the cache store keeps data in memory.
     *
     * The cache decision and the one-step read live in gp247_cache_lookup().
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
        return gp247_cache_lookup('cache_country', $build);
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
