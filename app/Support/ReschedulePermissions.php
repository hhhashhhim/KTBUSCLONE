<?php

namespace App\Support;

use App\Models\admin\Role;
use Illuminate\Support\Facades\Auth;

class ReschedulePermissions
{
    public static function allows(string $action = 'view'): bool
    {
        $user = Auth::user();
        if (!$user) return false;
        if ($user->is_super_admin) return true;
        $role = Role::find($user->role_id);
        if (!$role || (int) $role->company_id !== (int) $user->company_id) return false;
        if (CallCenterPermissions::isAdminRole($role->name)) return true;
        foreach ($role->permissions ?? [] as $menu) {
            if (empty($menu['allow'])) continue;
            foreach ($menu['childs'] ?? [] as $child) {
                if (($child['name'] ?? '') !== 'terminal-reschedule' || empty($child['allow'])) continue;
                foreach ($child['buttons'] ?? [] as $button) {
                    if (($button['name'] ?? '') === $action . '-reschedule-request') return !empty($button['allow']);
                }
            }
        }
        return false;
    }

    public static function authorize(string $action = 'view'): void
    {
        abort_unless(self::allows('view') && self::allows($action), 403, 'You do not have permission to manage reschedule requests.');
    }
}
