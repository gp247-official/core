<?php

namespace GP247\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class AdminRole extends Model
{
    /**
     * Slugs of the built-in roles: the whole permission model depends on them
     * (AdminUser::isAdministrator() / isViewAll() read the slug), so they are never
     * deleted and their slug never changes.
     */
    public const BUILT_IN_SLUGS = ['administrator', 'view.all'];

    protected $fillable = ['name', 'slug'];
    public $table       = GP247_DB_PREFIX.'admin_role';
    protected $connection = GP247_DB_CONNECTION;

    public function administrators()
    {
        return $this->belongsToMany(AdminUser::class, GP247_DB_PREFIX.'admin_role_user', 'role_id', 'user_id');
    }

    /**
     * A role belongs to many permissions.
     *
     * @return BelongsToMany
     */
    public function permissions()
    {
        return $this->belongsToMany(AdminPermission::class, GP247_DB_PREFIX.'admin_role_permission', 'role_id', 'permission_id');
    }

    /**
     * Whether this is a built-in role (administrator, view.all), identified by slug.
     *
     * @return bool
     *
     * @aidlc-unit rbac
     * @aidlc-story US-RBAC-003
     * @aidlc-adr admin-shell-rbac_rbac-management-administrator-only
     */
    public function isBuiltIn(): bool
    {
        return in_array((string) $this->getOriginal('slug', $this->slug), self::BUILT_IN_SLUGS, true);
    }

    /**
     * Check user has permission.
     *
     * @param $permission
     *
     * @return bool
     */
    public function can(string $permission): bool
    {
        return $this->permissions()->where('slug', $permission)->exists();
    }

    /**
     * Check user has no permission.
     *
     * @param $permission
     *
     * @return bool
     */
    public function cannot(string $permission): bool
    {
        return !$this->can($permission);
    }

    /**
     * Detach models from the relationship.
     *
     * @return void
     */
    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($model) {
            // WHY: a built-in role removed by any path (screen, plugin, tinker) would
            // silently strip every administrator of their power.
            if ($model->isBuiltIn()) {
                return false;
            }
            $model->administrators()->detach();
            $model->permissions()->detach();
        });
    }

    /**
     * Update info customer
     * @param  [array] $dataUpdate
     * @param  [int] $id
     */
    public static function updateInfo($dataUpdate, $id)
    {
        $dataUpdate = gp247_text_plain(data:$dataUpdate, stripTags: true);
        $obj        = self::find($id);
        return $obj->update($dataUpdate);
    }

    /**
     * Create new role
     * @return [type] [description]
     */
    public static function createRole($dataCreate)
    {
        $dataCreate = gp247_text_plain(data:$dataCreate, stripTags: true);
        return self::create($dataCreate);
    }
}
