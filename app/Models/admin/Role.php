<?php

namespace App\Models\admin;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;


class Role extends Model
{
    use HasFactory, SoftDeletes;
    protected $guarded = [];
    protected $casts = [
        'permissions' => 'array'
    ];
    public function getPermissionsAttribute($value)
    {
        return \App\Support\BookingPermissions::normalize(
            is_array($value) ? $value : (json_decode($value ?? '[]', true) ?: []),
            \App\Support\CallCenterPermissions::isAdminRole($this->name)
        );
    }
    protected static function booted()
    {
        static::saving(function ($role) {
            $role->permissions = $role->permissions ?? [];
            if (\App\Support\CallCenterPermissions::isAdminRole($role->name)) {
                $role->permissions = \App\Support\MobileAppPermissions::forCompanyAdmin(\App\Support\CallCenterPermissions::forCompanyAdmin($role->permissions ?? []));
            }
        });
    }
    public function company(){
        return $this->hasOne( Company::class,'id','company_id' );
    }
    public function addedBy()
    {
        return $this->hasOne(User::class, 'id', 'added_by');
    }

    public function updated_by()
    {
        return $this->hasOne(User::class, 'id', 'updated_by');
    }

    public function users()
    {
        return $this->hasMany(User::class, 'role_id', 'id');
    }
}
