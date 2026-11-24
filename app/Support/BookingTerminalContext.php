<?php

namespace App\Support;

use App\Models\Terminal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Operational terminal only: never changes the authenticated operator or their rights. */
class BookingTerminalContext
{
    public static function resolve($selectedId = null): Terminal
    {
        $user = Auth::user();
        $id = $selectedId ?: $user->terminal_id;
        $terminal = Terminal::where('company_id', $user->company_id)
            ->where('hide', 0)->whereKey($id)->first();

        if (!$terminal) {
            throw ValidationException::withMessages(['terminal' => 'Please select an active terminal belonging to your company.']);
        }
        if ((int) $terminal->id !== (int) $user->terminal_id && !checkForSubmenu('terminal-id')) {
            abort(403, 'You do not have permission to book from another terminal.');
        }

        return $terminal;
    }
}
