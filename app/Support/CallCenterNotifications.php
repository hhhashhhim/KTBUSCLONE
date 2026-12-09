<?php

namespace App\Support;

use App\Models\CallCenter\CallLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CallCenterNotifications
{
    // Called inside the call's transaction, after validation and its audit entry.
    public static function assigned(CallLog $call, User $actor, array $before = []): void
    {
        $ids = $call->assignees()->pluck('users.id')->map(function ($id) { return (int) $id; })->all();
        if ($call->assigned_to) { $ids[] = (int) $call->assigned_to; }
        $ids = array_values(array_unique($ids));
        $now = Carbon::now('Asia/Karachi')->format('Y-m-d H:i:s');
        $active = DB::table('call_center_notifications')->where('call_id', $call->id)->whereNull('superseded_at');
        if ($call->category !== 'C' || $call->status === 'closed') {
            $active->update(['superseded_at' => $now]);
            return;
        }
        (clone $active)->whereNotIn('recipient_id', $ids ?: [-1])->update(['superseded_at' => $now]);
        $notified = (clone $active)->pluck('recipient_id')->map(function ($id) { return (int) $id; })->all();
        foreach ($ids as $id) {
            if ($id === (int) $actor->id || in_array($id, $notified, true)) { continue; }
            DB::table('call_center_notifications')->insert([
                'company_id' => $call->company_id, 'recipient_id' => $id,
                'actor_id' => $actor->id, 'call_id' => $call->id, 'created_at' => $now,
            ]);
        }
    }
}
