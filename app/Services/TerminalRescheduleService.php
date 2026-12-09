<?php

namespace App\Services;

use App\Models\Terminal;
use App\Models\TerminalRescheduleRequest;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TerminalRescheduleService
{
    public static function enabled(): bool
    {
        return filter_var(config('services.terminal_reschedules.approval_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    // Caller holds the original ticket row locks for duplicate-request protection.
    public function submit(Request $request, $tickets)
    {
        if (!self::enabled() || $tickets->every(fn ($t) => $t->type === 'advance booking')) return null;
        $terminal = Terminal::where('company_id', Auth::user()->company_id)->find(Auth::user()->terminal_id);
        if (!$terminal || !$terminal->reschedule_allowed) {
            throw ValidationException::withMessages(['terminal' => 'Reschedule requests are not allowed for your terminal.']);
        }
        $ids = $tickets->keys()->map(fn ($id) => (int) $id)->values()->all();
        $duplicate = TerminalRescheduleRequest::where('company_id', Auth::user()->company_id)->where('status', 'pending')
            ->lockForUpdate()->get(['ticket_ids'])->contains(fn ($row) => count(array_intersect($ids, $row->ticket_ids)) > 0);
        if ($duplicate) throw ValidationException::withMessages(['request' => 'A pending reschedule request already exists for one of these tickets.']);
        $record = TerminalRescheduleRequest::create([
            'company_id' => Auth::user()->company_id, 'reference' => 'RS-' . strtoupper((string) Str::uuid()),
            'terminal_id' => $terminal->id, 'requested_by' => Auth::id(), 'status' => 'pending',
            'ticket_ids' => $ids, 'payload' => ['data' => $request->data],
        ]);
        $this->audit($record, 'submitted', $request);
        return $record;
    }

    public function audit(TerminalRescheduleRequest $record, string $action, Request $request): void
    {
        ActivityLog::create(['company_id' => $record->company_id, 'activity_by' => Auth::id(),
            'requested_host' => $request->ip(), 'message' => 'Reschedule request ' . $record->reference . ' ' . $action]);
    }
}
