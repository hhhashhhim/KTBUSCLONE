<?php

namespace App\Support;

use App\Models\admin\Role;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;

class BookingPermissions
{
    public const BOOK = 'can-book-ticket';
    public const MESSAGE = 'You can only reserve seats. Ask an authorized user to book or confirm the ticket.';

    // Upgrade legacy JSON on read, without a migration or repeatedly granting a
    // permission that an administrator has explicitly unchecked.
    public static function normalize(array $modules, bool $admin = false): array
    {
        foreach ($modules as &$module) {
            foreach ($module['childs'] ?? [] as $index => $child) {
                if (($child['name'] ?? '') !== 'bookings') continue;
                $buttons = $child['buttons'] ?? [];
                $found = false;
                foreach ($buttons as &$button) {
                    if (($button['name'] ?? '') === self::BOOK) {
                        $found = true;
                        if ($admin) $button['allow'] = true;
                    }
                }
                unset($button);
                if (!$found) {
                    $buttons[] = ['name' => self::BOOK, 'allow' => $admin || (!empty($module['allow']) && !empty($child['allow']))];
                }
                $module['childs'][$index]['buttons'] = $buttons;
            }
        }
        unset($module);
        return $modules;
    }

    public static function canBook(): bool
    {
        $user = Auth::user();
        if (!$user) return false;
        if ($user->is_super_admin) return true;
        // Fetch fresh permissions: changing the acting terminal must never change
        // the logged-in user's rights, and stale sessions must not bypass a revoke.
        $role = Role::find($user->role_id);
        if (!$role || (int) $role->company_id !== (int) $user->company_id) return false;
        if (CallCenterPermissions::isAdminRole($role->name)) return true;
        foreach ($role->permissions ?? [] as $module) {
            if (empty($module['allow'])) continue;
            foreach ($module['childs'] ?? [] as $child) {
                if (($child['name'] ?? '') !== 'bookings' || empty($child['allow'])) continue;
                foreach ($child['buttons'] ?? [] as $button) {
                    if (($button['name'] ?? '') === self::BOOK) return !empty($button['allow']);
                }
            }
        }
        return false;
    }

    public static function authorizeBooking(): void
    {
        if (!self::canBook()) {
            throw new HttpResponseException(response()->json([
                'message' => self::MESSAGE, 'errors' => ['booking' => [self::MESSAGE]],
            ], 403));
        }
    }
}
