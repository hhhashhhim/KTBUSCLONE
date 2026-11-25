<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\admin\Role;
use App\Models\Company;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RoleController extends Controller
{
    public function index()
    {
        if(!checkForSubmenu("roles"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        return Role::with('company:id,name')->where('company_id',Auth::user()->company_id)->latest('id')->get();
    }
    public function role(Request $request)
    {
        if(!checkForSubmenu("roles"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $role = Role::with('company:id,name')->when(!Auth::user()->is_super_admin, function ($query) {
            $query->where('company_id', Auth::user()->company_id);
        })->findOrFail($request->id);
        $company = Company::find($role->company_id);
        if ($company) {

            if ($role->permissions) {
                $modules = $role->permissions;
            }
            else{
                $modules = [];
                foreach ($company->modules as $i => $module) {

                    if ($module['allow'] == false) {
                        continue;
                        // If Main Module is not in permission then don't check its sub modules and return back to next module.
                    }
                    $module['allow'] = false;
                    if (in_array($module['name'] ?? '', ['call-center', 'mobile-app'], true)) {
                        foreach ($module['buttons'] ?? [] as $k => $button) { $module['buttons'][$k]['allow'] = false; }
                    }
                    // Setting default false value of main module so that the role does't inherit true as per from company permissions
                    foreach ($module['childs'] as $j => $childModule) {

                        if ($module['childs'][$j]['allow'] == false) {
                            unset($module['childs'][$j]);
                            continue;
                            // If sub module is false then vanish it from the permissions also
                        }
                        $module['childs'][$j]['allow'] = false;
                        if (($module['name'] ?? '') === 'mobile-app') {
                            foreach ($module['childs'][$j]['buttons'] ?? [] as $k => $button) { $module['childs'][$j]['buttons'][$k]['allow'] = false; }
                        }
                        if ($childModule['name'] === 'call-center') {
                            foreach ($module['childs'][$j]['buttons'] ?? [] as $k => $button) {
                                $module['childs'][$j]['buttons'][$k]['allow'] = false;
                            }
                        }
                        // Setting default false value so that the role does't inherit true as per from company permissions

                    }
                    $modules[] = $module;

                }

            }

            $modules = \App\Support\MobileAppPermissions::append(\App\Support\CallCenterPermissions::append($modules));
            if (\App\Support\CallCenterPermissions::isAdminRole($role->name)) {
                $modules = \App\Support\MobileAppPermissions::forCompanyAdmin(\App\Support\CallCenterPermissions::forCompanyAdmin($modules));
            }
            $modules = \App\Support\BookingPermissions::normalize(
                $this->stripUserWisePermissions($this->addMissingPermissions($modules)),
                \App\Support\CallCenterPermissions::isAdminRole($role->name)
            );

            return response()->json([
                'role' => $role,
                'permissions' => $modules,
                'call_center_privileges' => \App\Support\CallCenterPermissions::definitions(),
                'mobile_app_privileges' => \App\Support\MobileAppPermissions::definitions(),
                'mobile_app_company_permissions' => collect(\App\Support\MobileAppPermissions::append($company->modules ?? []))->firstWhere('name', 'mobile-app'),
                'can_update_permissions' => (bool) checkPermissionButtons('edit-role'),
            ], 200);

        }else{
            return response()->json([
                'Message' => "Company Not Found !!!!",
            ], 400);
        }

    }
    public function store(Request $request)
    {
        if(!checkPermissionButtons("add-role"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $this->validate($request, [
            'name' => 'required',
        ]);
        $role = Role::create([
            'name' => $request->name,
            'company_id' => Auth::user()->company_id,
            'permissions' => [],
        ]);
        ActivityLog::create([
            "activity_by" => Auth::user()->id,
            "message" => Auth::user()->name." | added role ($request->name)",
            "requested_host" => $request->ip(),
            "company_id" => Auth::user()->company_id
        ]);
        return Role::with('company')->find($role->id);
    }
    public function update(Request $request)
    {
        if(!checkForSubmenu("roles") || !checkPermissionButtons("edit-role"))
        {
            return response()->json(["Error" => ['You are not authorized to access this url']], 403);
        }
        $request->validate(['permissions' => 'required|array', 'permissions.*.allow' => 'required|boolean',
            'permissions.*.buttons.*.allow' => 'required|boolean',
            'permissions.*.childs.*.allow' => 'required|boolean', 'permissions.*.childs.*.buttons.*.allow' => 'required|boolean']);
        Role::when(!Auth::user()->is_super_admin, function ($query) {
            $query->where('company_id', Auth::user()->company_id);
        })->findOrFail($request->id)->update([
            'name' => $request->name,
            'company_id' => auth()->user()->is_super_admin == 0 ? auth()->user()->company_id : $request->company_id,
            'permissions' => \App\Support\MobileAppPermissions::append(\App\Support\CallCenterPermissions::append($request->permissions)),
        ]);
        ActivityLog::create([
            "activity_by" => Auth::user()->id,
            "message" => Auth::user()->name." | updated role ($request->name)",
            "requested_host" => $request->ip(),
            "company_id" => Auth::user()->company_id
        ]);
        return response()->json([
            'message' => 'updated successfully',
        ], 201);
    }
    // public function delete(Request $request)
    // {
    //     return Role::find($request->id)->delete();
    // }
    public function permissions()
    {
        return $permissions = [
            [
                'name' => "roles",
                'create' => false,
                'read' => false,
                'update' => false,
                'delete' => false,
            ],
            [
                'name' => "users",
                'create' => false,
                'read' => false,
                'update' => false,
                'delete' => false,
            ],
            [
                'name' => "profile",
                'create' => false,
                'read' => false,
                'update' => false,
                'delete' => false,
            ]
        ];
    }

    private function addMissingPermissions(array $modules): array
    {
        $permissionsBySubmenu = [
            'bookings' => ['re-assign-bus'],
            'confirm-cancel' => ['all-user-filter'],
            'sales' => ['all-user-filter'],
            'terminal-sale' => ['all-user-filter'],
            'loyaltyCardAssign' => ['delete-assign-card'],
            'discountCardAssign' => ['delete-assign-discount'],
        ];

        foreach ($modules as &$module) {
            if (!isset($module['childs']) || !is_array($module['childs'])) {
                continue;
            }

            foreach ($module['childs'] as &$submenu) {
                if (!isset($permissionsBySubmenu[$submenu['name'] ?? null])) {
                    continue;
                }

                $submenu['buttons'] = $submenu['buttons'] ?? [];
                $existingNames = array_column($submenu['buttons'], 'name');

                foreach ($permissionsBySubmenu[$submenu['name']] as $permission) {
                    if (!in_array($permission, $existingNames, true)) {
                        $submenu['buttons'][] = [
                            'name' => $permission,
                            'allow' => false,
                        ];
                    }
                }
            }
            unset($submenu);
        }
        unset($module);

        return $modules;
    }

    private function stripUserWisePermissions(array $modules): array
    {
        $userWisePermissions = ['assign-bus'];

        foreach ($modules as &$module) {
            if (!isset($module['childs']) || !is_array($module['childs'])) {
                continue;
            }

            foreach ($module['childs'] as &$submenu) {
                if (!isset($submenu['buttons']) || !is_array($submenu['buttons'])) {
                    continue;
                }

                $submenu['buttons'] = array_values(array_filter(
                    $submenu['buttons'],
                    fn ($button) => !in_array($button['name'] ?? null, $userWisePermissions, true)
                ));
            }
            unset($submenu);
        }
        unset($module);

        return $modules;
    }
}
// :checked="mod"
// :value="true"
