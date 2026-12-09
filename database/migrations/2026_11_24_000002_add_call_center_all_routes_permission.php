<?php

use App\Support\CallCenterPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

class AddCallCenterAllRoutesPermission extends Migration
{
    public function up()
    {
        DB::table('companies')->orderBy('id')->each(function ($company) {
            $modules = json_decode($company->modules ?? '[]', true) ?: [];
            DB::table('companies')->where('id', $company->id)->update([
                'modules' => json_encode(CallCenterPermissions::append($modules, true)),
            ]);
        });

        DB::table('roles')->orderBy('id')->each(function ($role) {
            $modules = json_decode($role->permissions ?? '[]', true) ?: [];
            $old = collect($modules)->firstWhere('name', 'call-center');
            $buttons = array_column($old['buttons'] ?? [], 'allow', 'name');
            $previous = array_filter(CallCenterPermissions::definitions(), function ($item) {
                return $item['name'] !== 'call-center-all-routes';
            });
            $fullyPrivileged = !empty($old['allow']);
            foreach ($previous as $item) {
                if (empty($buttons[$item['name']])) { $fullyPrivileged = false; break; }
            }
            $modules = CallCenterPermissions::isAdminRole($role->name)
                ? CallCenterPermissions::forCompanyAdmin($modules)
                : CallCenterPermissions::append($modules);
            if ($fullyPrivileged) {
                foreach ($modules as &$module) {
                    if (($module['name'] ?? '') !== 'call-center') { continue; }
                    foreach ($module['buttons'] as &$button) {
                        if ($button['name'] === 'call-center-all-routes') { $button['allow'] = true; }
                    }
                    unset($button);
                }
                unset($module);
            }
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode($modules)]);
        });
    }

    public function down()
    {
        // Keep explicitly configured grants; revocation would surprise existing agents.
    }
}
