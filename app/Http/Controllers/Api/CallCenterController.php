<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CallCenter\CallLog;
use App\Models\Customer;
use App\Models\Terminal;
use App\Models\User;
use App\Support\CallCenterScope as Scope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CallCenterController extends Controller
{
    private const CATEGORIES = ['GI' => 'General Information', 'BK' => 'Confirmed Booking', 'C' => 'Complaint', 'FU' => 'Follow-up', 'RF' => 'Refund', 'RS' => 'Reschedule'];
    private const DIRECTIONS = ['incoming' => 'Incoming', 'outgoing' => 'Outgoing'];
    private const RESPONSES = ['agreed' => 'Agreed', 'declined' => 'Declined', 'not_reached' => 'No answer'];
    private const STATUSES = ['new' => 'New', 'in_progress' => 'In progress', 'waiting' => 'Waiting', 'closed' => 'Closed'];

    private function authorizeAccess(Request $request, ?string $action = null): void
    {
        abort_unless($request->user()->company_id && Scope::allows($request->user(), 'call-center'), 403, 'Call center access denied.');
        if ($action) { abort_unless(Scope::allows($request->user(), 'call-center-' . $action), 403, 'Your role does not allow this call center action.'); }
    }

    private function authorizeRead(Request $request, CallLog $call): void
    {
        abort_unless(Scope::allows($request->user(), 'call-center-view-calls')
            || ($call->category === 'C' && Scope::allows($request->user(), 'call-center-view-complaints')), 403, 'Call viewing permission required.');
    }

    private function response($data, int $status = 200)
    {
        return response()->json(['status' => true, 'data' => $data], $status);
    }

    private function now(): Carbon { return Carbon::now('Asia/Karachi'); }

    public function options(Request $request)
    {
        $this->authorizeAccess($request);
        $user = $request->user();
        $all = Scope::allows($user, 'call-center-all-terminals');
        $agents = User::with(['role', 'company'])->where('company_id', $user->company_id)->where('hide', 0)
            ->when(!$all, function ($q) use ($user) { $q->where('terminal_id', $user->terminal_id); })
            ->get()->filter(function ($agent) { return Scope::allows($agent, 'call-center'); })
            ->map(function ($agent) { return $agent->only(['id', 'name', 'terminal_id']) + ['can_view_complaints' => Scope::allows($agent, 'call-center-view-complaints')]; })->values();
        $terminals = Terminal::where('company_id', $user->company_id)->where('hide', 0)
            ->when(!$all, function ($q) use ($user) { $q->where('id', $user->terminal_id); })->get(['id', 'name']);
        return $this->response([
            'categories' => $this->choices(self::CATEGORIES), 'statuses' => $this->choices(self::STATUSES),
            'call_directions' => $this->choices(self::DIRECTIONS),
            'customer_responses' => $this->choices(self::RESPONSES),
            'shifts' => [1, 2, 3], 'agents' => $agents, 'terminals' => $terminals,
            'lookup_scope' => ['all_terminals' => $all, 'all_routes' => Scope::allows($user, 'call-center-all-routes') || $user->route_ids === 'all'],
            'permissions' => $this->permissions($request),
            'current_user' => $user->only(['id', 'name', 'terminal_id']), 'timezone' => 'Asia/Karachi',
        ]);
    }

    private function permissions(Request $request): array
    {
        $permissions = ['view' => true];
        foreach (\App\Support\CallCenterPermissions::definitions() as $definition) {
            $key = str_replace('-', '_', substr($definition['name'], strlen('call-center-')));
            $permissions[$key] = Scope::allows($request->user(), $definition['name']);
        }
        $permissions['create'] = $permissions['create_calls'];
        $permissions['update'] = $permissions['edit_calls'];
        $permissions['reports'] = $permissions['shift_report'] || $permissions['daily_report'];
        $permissions['review'] = $permissions['review_reports'] && $permissions['supervise'];
        return $permissions;
    }

    private function choices(array $values): array
    {
        return collect($values)->map(function ($label, $value) { return compact('value', 'label'); })->values()->all();
    }

    private function assigneeIds(CallLog $call): array
    {
        $ids = $call->assignees()->pluck('users.id')->map(function ($id) { return (int) $id; })->all();
        if ($call->assigned_to) { $ids[] = (int) $call->assigned_to; }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    private function syncAssignees(CallLog $call, Request $request): void
    {
        $ids = $request->exists('assigned_to_ids') ? array_map('intval', $request->input('assigned_to_ids', []))
            : ($call->assigned_to ? [(int) $call->assigned_to] : []);
        if (!$ids && $call->assigned_to) { $ids = [(int) $call->assigned_to]; }
        $call->assignees()->sync($ids);
        $call->unsetRelation('assignees');
    }

    public function passengers(Request $request)
    {
        $this->authorizeAccess($request, 'passenger-lookup');
        $request->validate(['search_by' => ['required', 'string', Rule::in(['phone', 'ticket', 'cnic'])], 'q' => 'required|string|min:1|max:50']);
        $search = trim($request->q);
        if ($request->search_by === 'ticket' && (!preg_match('/^[0-9]{1,18}$/', $search) || ltrim($search, '0') === '')) {
            throw ValidationException::withMessages(['q' => 'Enter a numeric ticket, booking or invoice number.']);
        }
        $tickets = Scope::tickets($request);
        $customers = Customer::where('company_id', $request->user()->company_id);
        if ($request->search_by === 'ticket') {
            $tickets->where(function ($q) use ($search) {
                $q->where('booking_no', $search)->orWhere('invoice_id', $search);
                if (ctype_digit($search)) { $q->orWhere('id', (int) $search); }
            });
            $customers->whereIn('id', (clone $tickets)->select('customer_id'));
        } else {
            $digits = preg_replace('/\D/', '', $search);
            if (($request->search_by === 'cnic' && strlen($digits) !== 13) || ($request->search_by === 'phone' && strlen($digits) < 10)) {
                throw ValidationException::withMessages(['q' => 'Enter a complete phone number or 13-digit CNIC.']);
            }
            $field = $request->search_by === 'cnic' ? 'cnic' : 'contact';
            $variants = [$digits];
            if ($field === 'contact') {
                if (strlen($digits) === 12 && substr($digits, 0, 2) === '92') { $variants[] = '0' . substr($digits, 2); }
                if (strlen($digits) === 11 && substr($digits, 0, 1) === '0') { $variants[] = '92' . substr($digits, 1); }
            }
            $customers->whereIn(DB::raw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($field, '-', ''), ' ', ''), '+', ''), '(', ''), ')', '')"), $variants);
            // Find exact customer matches before examining their scoped tickets.
            // Otherwise MySQL can materialize the entire company's ticket history.
            $matchingIds = (clone $customers)->pluck('id');
            if ($matchingIds->isEmpty()) { return $this->response(['passengers' => []]); }
            $tickets->whereIn('customer_id', $matchingIds);
            $customers->whereIn('id', (clone $tickets)->select('customer_id'));
        }
        $rows = $customers->orderByDesc('id')->limit(20)->get()->map(function ($customer) use ($tickets) {
            $bookings = (clone $tickets)->where('customer_id', $customer->id)->with(['terminal:id,name', 'departure_city:id,name', 'destination_city:id,name'])
                ->orderByDesc('id')->limit(25)->get()->map(function ($ticket) {
                    $cancelled = $ticket->deleted_at !== null;
                    return array_merge($ticket->only(['id', 'invoice_id', 'booking_no', 'seat_no', 'type', 'schedule_date', 'schedule_time', 'seat_fare', 'terminal_id']), [
                        'terminal_name' => optional($ticket->terminal)->name,
                        'departure' => optional($ticket->departure_city)->name, 'destination' => optional($ticket->destination_city)->name,
                        'payment_status' => $ticket->type === 'canceled' ? 'cancelled' : (!$cancelled && $ticket->type === 'booked' ? 'recorded_booking' : 'unconfirmed'),
                        'can_link_booking' => !$cancelled && $ticket->type === 'booked',
                    ]);
                });
            return ['id' => $customer->id, 'name' => $customer->name, 'contact' => $customer->contact,
                'cnic_masked' => '*********' . substr(preg_replace('/\D/', '', $customer->cnic), -4), 'tickets' => $bookings];
        });
        return $this->response(['passengers' => $rows]);
    }

    public function index(Request $request)
    {
        $this->authorizeAccess($request);
        $viewCalls = Scope::allows($request->user(), 'call-center-view-calls');
        abort_unless($viewCalls || Scope::allows($request->user(), 'call-center-view-complaints'), 403, 'Call viewing permission required.');
        $this->validateFilters($request, false);
        $query = Scope::calls($request)->with(['agent', 'assignee', 'assignees', 'passenger', 'terminal', 'resolver']);
        if (!$viewCalls) { $query->where('category', 'C'); }
        $this->applyFilters($query, $request);
        if ($request->queue === 'awaiting_agreement') { $query->whereIn('category', ['RF', 'RS'])->where('customer_response', 'not_reached')->where('status', '!=', 'closed'); }
        if ($request->queue === 'today') { $query->where('call_date', $request->date ?: $this->now()->toDateString()); }
        if ($request->queue === 'callbacks_due') {
            $query->whereNotNull('callback_at')->where('callback_at', '<=', $this->now()->format('Y-m-d H:i:s'))->where('status', '!=', 'closed')->orderBy('callback_at');
        }
        if ($request->queue === 'open_complaints') { $query->where('category', 'C')->where('status', '!=', 'closed'); }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $digits = preg_replace('/\D/', '', $search);
                if (strlen($digits) >= 10 && preg_match('/^[0-9+()\-\s]+$/', $search)) {
                    $variants = [$digits];
                    if (substr($digits, 0, 2) === '92') { $variants[] = '0' . substr($digits, 2); }
                    if (substr($digits, 0, 1) === '0') { $variants[] = '92' . substr($digits, 1); }
                    $q->whereIn(DB::raw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(caller_phone, '-', ''), ' ', ''), '+', ''), '(', ''), ')', '')"), $variants);
                }
                elseif (preg_match('/^(?:CC-)?(\d+)$/i', $search, $match)) { $q->where('id', $match[1])->orWhere('caller_phone', $search); }
                else { $q->where('caller_name', 'like', '%' . addcslashes($search, '%_') . '%')->orWhere('external_reference', $search); }
            });
        }
        if ($request->boolean('pending_callbacks')) { $query->whereNotNull('callback_at')->where('status', '!=', 'closed'); }
        $calls = $query->orderByDesc('called_at')->orderByDesc('id')->paginate(25);
        if (Scope::allows($request->user(), 'call-center-view-complaints')) { $this->attachComplaintUpdates($calls->getCollection(), $request); }
        return $this->response($calls);
    }

    public function history(Request $request)
    {
        $this->authorizeAccess($request, 'view-history');
        $request->validate(['customer_id' => 'nullable|integer|min:1', 'phone' => 'nullable|string|max:25']);
        $customerId = $request->customer_id;
        $phone = $request->phone;
        if ($customerId) {
            $customer = Customer::where('company_id', $request->user()->company_id)->whereIn('id', Scope::tickets($request)->where('customer_id', $customerId)->select('customer_id'))->findOrFail($customerId);
            $phone = $customer->contact;
        }
        $digits = preg_replace('/\D/', '', $phone ?? '');
        if (!$customerId && strlen($digits) < 10) { throw ValidationException::withMessages(['phone' => 'Enter a complete phone number.']); }
        $variants = [$digits];
        if (strlen($digits) === 12 && substr($digits, 0, 2) === '92') { $variants[] = '0' . substr($digits, 2); }
        if (strlen($digits) === 11 && substr($digits, 0, 1) === '0') { $variants[] = '92' . substr($digits, 1); }
        $query = Scope::calls($request)->with(['agent', 'assignee', 'assignees'])->where(function ($q) use ($customerId, $variants, $digits) {
            if ($customerId) { $q->where('customer_id', $customerId); }
            if (strlen($digits) >= 10) {
                $method = $customerId ? 'orWhereIn' : 'whereIn';
                $q->$method(DB::raw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(caller_phone, '-', ''), ' ', ''), '+', ''), '(', ''), ')', '')"), $variants);
            }
        });
        $open = (clone $query)->where('category', 'C')->where('status', '!=', 'closed');
        return $this->response([
            'recent_calls' => (clone $query)->orderByDesc('called_at')->orderByDesc('id')->limit(5)->get(),
            'open_complaints' => (clone $open)->orderByDesc('called_at')->orderByDesc('id')->limit(10)->get(),
            'open_complaint_count' => $open->count(),
        ]);
    }

    public function show(Request $request, int $id)
    {
        $this->authorizeAccess($request);
        $call = Scope::calls($request)->with(['agent', 'assignee', 'assignees', 'passenger', 'terminal', 'resolver'])->findOrFail($id);
        $this->authorizeRead($request, $call);
        if ($call->category === 'C' && Scope::allows($request->user(), 'call-center-view-complaints')) { $this->attachComplaintUpdates(collect([$call]), $request); }
        if (Scope::allows($request->user(), 'call-center-view-audit')) { $call->setAttribute('audit', DB::table('call_center_audits')->where('call_id', $call->id)->orderBy('id')->get()->map(function ($audit) use ($request) {
            $audit->changes = json_decode($audit->changes, true);
            $audit->actor = User::where('company_id', $request->user()->company_id)->find($audit->actor_id, ['id', 'name']);
            return $audit;
        })); }
        return $this->response($call);
    }

    public function store(Request $request)
    {
        $this->authorizeAccess($request, 'create-calls');
        $user = $request->user();
        abort_unless($user->terminal_id && Terminal::where('company_id', $user->company_id)->where('id', $user->terminal_id)->where('hide', 0)->exists(), 422, 'Assign an active terminal to this agent first.');
        $data = array_merge(['status' => 'new', 'seat_count' => 0, 'call_direction' => 'incoming'], $this->validatedCall($request));
        $call = DB::transaction(function () use ($request, $data, $user) {
            $call = CallLog::create(array_merge($data, [
                'company_id' => $user->company_id, 'terminal_id' => $user->terminal_id, 'agent_id' => $user->id,
                'called_at' => $this->now()->format('Y-m-d H:i:s'), 'call_date' => $data['call_date'] ?? $this->now()->toDateString(),
            ]));
            $this->syncAssignees($call, $request);
            $this->audit($call, $request, 'created', $call->getAttributes());
            $this->resolveParent($call, $request);
            \App\Support\CallCenterNotifications::assigned($call, $user);
            return $call;
        });
        return $this->response($call->load(['agent', 'assignee', 'assignees', 'passenger', 'terminal']), 201);
    }

    public function update(Request $request, int $id)
    {
        $this->authorizeAccess($request, 'edit-calls');
        $call = DB::transaction(function () use ($request, $id) {
            $call = Scope::calls($request)->lockForUpdate()->findOrFail($id);
            $this->authorizeRead($request, $call);
            $before = $call->getAttributes();
            $before['assigned_to_ids'] = $this->assigneeIds($call);
            $call->fill($this->validatedCall($request, $call));
            $changes = [];
            foreach ($call->getDirty() as $key => $value) { $changes[$key] = ['from' => $before[$key] ?? null, 'to' => $value]; }
            if ($changes) { $call->save(); }
            if ($request->exists('assigned_to_ids') || $request->exists('assigned_to') || $call->wasChanged('assigned_to')) {
                $this->syncAssignees($call, $request);
                $afterIds = $this->assigneeIds($call);
                if ($before['assigned_to_ids'] !== $afterIds) {
                    $changes['assigned_to_ids'] = ['from' => $before['assigned_to_ids'], 'to' => $afterIds];
                }
            }
            if ($changes) { $this->audit($call, $request, 'updated', $changes); }
            $this->resolveParent($call, $request);
            \App\Support\CallCenterNotifications::assigned($call, $request->user(), $before);
            return $call;
        });
        return $this->response($call->load(['agent', 'assignee', 'assignees', 'passenger', 'terminal']));
    }

    public function complaintAssignees(Request $request, int $id)
    {
        $this->authorizeComplaintAssignment($request);
        $call = Scope::calls($request)->findOrFail($id);
        abort_unless($call->category === 'C', 422, 'This call is not a complaint.');
        $agents = User::with(['role', 'company'])->where('company_id', $call->company_id)->where('hide', 0)->orderBy('name')->get()
            ->filter(function ($agent) use ($call) {
                if (!Scope::allows($agent, 'call-center-view-complaints')) { return false; }
                return (int) $agent->terminal_id === (int) $call->terminal_id
                    || Scope::allows($agent, 'call-center-all-terminals');
            })->map(function ($agent) { return $agent->only(['id', 'name']); })->values();
        return $this->response($agents);
    }

    private function authorizeComplaintAssignment(Request $request): void
    {
        $this->authorizeAccess($request, 'view-complaints');
        $this->authorizeAccess($request, 'edit-calls');
        $this->authorizeAccess($request, 'assign-calls');
    }

    public function assignComplaint(Request $request, int $id)
    {
        $this->authorizeComplaintAssignment($request);
        $request->validate([
            'assigned_to' => 'required_without:assigned_to_ids|nullable|integer|min:1',
            'assigned_to_ids' => 'required_without:assigned_to|array|min:1|max:20',
            'assigned_to_ids.*' => 'integer|min:1|distinct',
            'expected_assigned_to' => 'present|nullable|integer|min:1',
            'expected_assigned_to_ids' => 'sometimes|array',
            'expected_assigned_to_ids.*' => 'integer|min:1',
        ]);
        $call = DB::transaction(function () use ($request, $id) {
            $call = Scope::calls($request)->lockForUpdate()->findOrFail($id);
            abort_unless($call->category === 'C', 422, 'This call is not a complaint.');
            abort_if($call->status === 'closed', 409, 'This complaint has been closed. Refresh before assigning it.');
            $beforeIds = $this->assigneeIds($call);
            $requestedIds = $request->exists('assigned_to_ids') ? array_map('intval', $request->assigned_to_ids) : [(int) $request->assigned_to];
            sort($requestedIds);
            // Retries of a successful handover do not duplicate history or notifications.
            if ($beforeIds === $requestedIds) { return $call; }
            abort_if((int) $call->assigned_to !== (int) $request->expected_assigned_to, 409, 'The responsible person has changed. Refresh before assigning it.');
            if ($request->exists('expected_assigned_to_ids')) {
                $expected = array_map('intval', $request->expected_assigned_to_ids);
                sort($expected);
                abort_if($expected !== $beforeIds, 409, 'The responsible people have changed. Refresh before assigning them.');
            }
            // Reuse existing assignment validation, accepting only the responsible person.
            $assignment = Request::create('/', 'PATCH', $request->exists('assigned_to_ids')
                ? ['assigned_to_ids' => $request->assigned_to_ids]
                : ['assigned_to' => $request->assigned_to]);
            $assignment->setUserResolver(function () use ($request) { return $request->user(); });
            $data = $this->validatedCall($assignment, $call);
            $before = $call->getAttributes();
            $call->assigned_to = $data['assigned_to'];
            $call->save();
            $this->syncAssignees($call, $assignment);
            $before['assigned_to_ids'] = $beforeIds;
            $this->audit($call, $request, 'updated', [
                'assigned_to' => ['from' => $before['assigned_to'], 'to' => $call->assigned_to],
                'assigned_to_ids' => ['from' => $beforeIds, 'to' => $requestedIds],
            ]);
            \App\Support\CallCenterNotifications::assigned($call, $request->user(), $before);
            return $call;
        });
        $this->attachComplaintUpdates(collect([$call]), $request);
        $call->setAttribute('can_view', Scope::calls($request)->whereKey($call->id)->exists());
        return $this->response($call->load(['agent', 'assignee', 'assignees', 'passenger', 'terminal', 'resolver']));
    }

    private function complaintHistoryAudits(array $callIds)
    {
        return DB::table('call_center_audits')->whereIn('call_id', $callIds)->where(function ($query) {
            $query->whereIn('action', ['complaint_update', 'closed'])->orWhere(function ($assignment) {
                $assignment->where('action', 'updated')->where(function ($people) {
                    $people->whereNotNull('changes->assigned_to')->orWhereNotNull('changes->assigned_to_ids');
                });
            });
        });
    }

    public function complaintUpdates(Request $request, int $id)
    {
        $this->authorizeAccess($request, 'view-complaints');
        $request->validate(['page' => 'nullable|integer|min:1']);
        $call = Scope::calls($request)->findOrFail($id);
        abort_unless($call->category === 'C', 422, 'This call is not a complaint.');
        $followupIds = array_keys($this->complaintFollowups([$call->id], $request));
        $audits = $this->complaintHistoryAudits([$call->id])
            ->select(['id', 'actor_id', 'created_at', 'call_id', 'changes', 'action'])
            ->selectRaw("'audit' as source, 1 as source_order, NULL as remarks, NULL as callback_at, NULL as status");
        $followups = Scope::callsWithinBoundaries($request)->where('category', 'FU')->whereIn('id', $followupIds)->toBase()
            ->select(['id', 'agent_id as actor_id', 'called_at as created_at', 'id as call_id'])
            ->selectRaw("NULL as changes, 'follow_up' as action, 'follow_up' as source, 0 as source_order")
            ->addSelect(['remarks', 'callback_at', 'status']);
        $history = DB::query()->fromSub($audits->unionAll($followups), 'complaint_history')
            ->orderByDesc('created_at')->orderByDesc('source_order')->orderByDesc('id')->paginate(25);
        $history->setCollection($this->complaintEntries($history->getCollection(), $request));
        return $this->response($history);
    }

    public function addComplaintUpdate(Request $request, int $id)
    {
        $this->authorizeAccess($request, 'view-complaints');
        $this->authorizeAccess($request, 'update-complaints');
        $request->validate(['remarks' => 'required|string|max:5000', 'request_id' => 'required|uuid']);
        $remarks = trim($request->remarks);
        if ($remarks === '') { throw ValidationException::withMessages(['remarks' => 'Enter an update (up to 5000 characters).']); }
        $call = DB::transaction(function () use ($request, $id, $remarks) {
            $call = Scope::calls($request)->lockForUpdate()->findOrFail($id);
            abort_unless($call->category === 'C', 422, 'This call is not a complaint.');
            // A retry of the same draft must not append the same update twice.
            $saved = DB::table('call_center_audits')->where('call_id', $call->id)->where('action', 'complaint_update')
                ->where('changes->request_id', $request->request_id)->first();
            if ($saved) {
                abort_unless((json_decode($saved->changes, true)['remarks'] ?? null) === $remarks, 409, 'This update request has already been used. Refresh before saving again.');
                return $call;
            }
            abort_if($call->status === 'closed', 409, 'This complaint has been closed. Refresh the list to see its resolution.');
            $this->audit($call, $request, 'complaint_update', ['remarks' => $remarks, 'request_id' => $request->request_id]);
            return $call;
        });
        $this->attachComplaintUpdates(collect([$call]), $request);
        return $this->response($call->load(['agent', 'assignee', 'terminal', 'resolver']));
    }

    private function complaintEntries($entries, Request $request)
    {
        $personIds = $entries->pluck('actor_id')->all();
        foreach ($entries as $entry) {
            $changes = json_decode($entry->changes ?? '{}', true);
            $change = $changes['assigned_to'] ?? [];
            foreach (['from', 'to'] as $side) { if (!empty($change[$side])) { $personIds[] = $change[$side]; } }
            foreach (['from', 'to'] as $side) {
                foreach ($changes['assigned_to_ids'][$side] ?? [] as $id) { $personIds[] = $id; }
            }
        }
        $actors = User::where('company_id', $request->user()->company_id)->whereIn('id', $personIds)->get(['id', 'name'])->keyBy('id');
        return $entries->map(function ($entry) use ($actors) {
            if (($entry->source ?? null) === 'follow_up') {
                return ['id' => 'follow-up-' . $entry->id, 'kind' => 'follow_up', 'call_id' => (int) $entry->call_id,
                    'reference' => 'CC-' . $entry->call_id, 'remarks' => $entry->remarks,
                    'created_at' => $entry->created_at, 'actor' => $actors->get($entry->actor_id),
                    'callback_at' => $entry->status === 'closed' ? null : $entry->callback_at];
            }
            $changes = json_decode($entry->changes, true) ?: [];
            if ($entry->action === 'updated' && (isset($changes['assigned_to']) || isset($changes['assigned_to_ids']))) {
                $person = function ($id) use ($actors) {
                    return $id ? ($actors->get($id) ?: ['id' => (int) $id, 'name' => 'Former user #' . $id]) : null;
                };
                $from = $changes['assigned_to_ids']['from'] ?? array_filter([$changes['assigned_to']['from'] ?? null]);
                $to = $changes['assigned_to_ids']['to'] ?? array_filter([$changes['assigned_to']['to'] ?? null]);
                return ['id' => $entry->id, 'kind' => 'assignment', 'created_at' => $entry->created_at,
                    'actor' => $actors->get($entry->actor_id), 'from_assignee' => $person($changes['assigned_to']['from'] ?? null),
                    'to_assignee' => $person($changes['assigned_to']['to'] ?? null),
                    'from_assignees' => array_values(array_map($person, $from)),
                    'to_assignees' => array_values(array_map($person, $to))];
            }
            return ['id' => $entry->id, 'kind' => $entry->action === 'closed' ? 'closed' : 'update',
                'remarks' => $entry->action === 'closed' ? ($changes['resolution_remarks']['to'] ?? '') : ($changes['remarks'] ?? ''),
                'created_at' => $entry->created_at, 'actor' => $actors->get($entry->actor_id)];
        });
    }

    private function complaintFollowups(array $complaintIds, Request $request): array
    {
        // The roots were authorized by Scope::calls. Their conversation history
        // includes other staff's related calls without granting access to those
        // staff's unrelated calls. Company, terminal and ticket-route limits remain.
        $roots = array_combine($complaintIds, $complaintIds);
        $parents = $complaintIds;
        $followups = [];
        while ($parents) {
            $next = [];
            foreach (array_chunk($parents, 500) as $chunk) {
                $children = Scope::callsWithinBoundaries($request)->where('category', 'FU')->whereIn('parent_call_id', $chunk)
                    ->whereColumn('id', '>', 'parent_call_id')->get(['id', 'parent_call_id']);
                foreach ($children as $child) {
                    if (isset($roots[$child->id])) { continue; }
                    $roots[$child->id] = $roots[$child->parent_call_id];
                    $followups[$child->id] = $roots[$child->id];
                    $next[] = $child->id;
                }
            }
            $parents = $next;
        }
        return $followups;
    }

    private function attachComplaintUpdates($calls, Request $request): void
    {
        $complaints = $calls->where('category', 'C');
        if ($complaints->isEmpty()) { return; }
        $ids = DB::table('call_center_audits')->whereIn('call_id', $complaints->pluck('id'))->where('action', 'complaint_update')
            ->selectRaw('MAX(id)')->groupBy('call_id');
        $entries = DB::table('call_center_audits')->whereIn('id', $ids)->get();
        $counts = $this->complaintHistoryAudits($complaints->pluck('id')->all())
            ->select('call_id')->selectRaw('COUNT(*) as total')->groupBy('call_id')->pluck('total', 'call_id');
        $followupCounts = array_count_values($this->complaintFollowups($complaints->pluck('id')->all(), $request));
        $formatted = $this->complaintEntries($entries, $request)->keyBy('id');
        $entries = $entries->keyBy('call_id');
        foreach ($complaints as $call) {
            $entry = $entries->get($call->id);
            $call->setAttribute('latest_complaint_update', $entry ? $formatted->get($entry->id) : null);
            $call->setAttribute('complaint_history_count', (int) $counts->get($call->id, 0) + ($followupCounts[$call->id] ?? 0));
        }
    }

    public function closeComplaint(Request $request, int $id)
    {
        $this->authorizeAccess($request, 'close-complaints');
        $request->validate(['resolution_remarks' => 'required|string|max:5000']);
        $call = DB::transaction(function () use ($request, $id) {
            $call = Scope::calls($request)->lockForUpdate()->findOrFail($id);
            abort_unless($call->category === 'C', 422, 'This call is not a complaint.');
            $this->finishComplaint($call, $request, $request->resolution_remarks);
            return $call;
        });
        return $this->response($call->load(['agent', 'assignee', 'terminal', 'resolver']));
    }

    private function finishComplaint(CallLog $call, Request $request, string $remarks, string $errorField = 'resolution_remarks', ?int $followupId = null): void
    {
        $this->authorizeAccess($request, 'view-complaints');
        $this->authorizeAccess($request, 'close-complaints');
        $remarks = trim($remarks);
        if ($remarks === '' || mb_strlen($remarks) > 5000) {
            throw ValidationException::withMessages([$errorField => 'Enter closing remarks (up to 5000 characters).']);
        }
        if ($call->status === 'closed') { return; }
        $before = $call->getAttributes();
        $call->fill(['status' => 'closed', 'callback_at' => null, 'resolution_remarks' => $remarks,
            'resolved_at' => $this->now()->format('Y-m-d H:i:s'), 'resolved_by' => $request->user()->id]);
        $changes = [];
        foreach ($call->getDirty() as $key => $value) { $changes[$key] = ['from' => $before[$key] ?? null, 'to' => $value]; }
        if ($followupId !== null) { $changes['resolved_by_call'] = $followupId; }
        $call->save();
        $this->audit($call, $request, 'closed', $changes);
    }

    private function validatedCall(Request $request, ?CallLog $existing = null): array
    {
        $required = $existing ? 'sometimes' : 'required';
        $rules = [
            'shift' => [$required, 'integer', 'between:1,3'], 'category' => [$required, 'string', Rule::in(array_keys(self::CATEGORIES))],
            'call_direction' => ['sometimes', 'required', 'string', Rule::in(array_keys(self::DIRECTIONS))],
            'status' => ['sometimes', 'string', Rule::in(array_keys(self::STATUSES))], 'caller_name' => 'nullable|string|max:120',
            'caller_phone' => 'nullable|string|max:25|regex:/^[0-9+()\-\s]+$/', 'customer_id' => 'nullable|integer|min:1',
            'ticket_id' => 'nullable|integer|min:1', 'seat_count' => 'sometimes|integer|min:0|max:100', 'remarks' => 'nullable|string|max:5000',
            'assigned_to' => 'nullable|integer|min:1', 'assigned_to_ids' => 'sometimes|array|max:20',
            'assigned_to_ids.*' => 'integer|min:1|distinct', 'callback_at' => 'nullable|date_format:Y-m-d H:i:s',
            'parent_call_id' => 'nullable|integer|min:1', 'external_reference' => 'nullable|string|max:100',
            'inquiry_topic' => ['nullable', Rule::in(['fare', 'timings', 'terminal', 'other'])],
            'complaint_from_city' => 'nullable|string|max:120', 'complaint_to_city' => 'nullable|string|max:120',
            'complaint_bus_time' => 'nullable|date_format:H:i', 'complaint_seat_number' => 'nullable|string|max:20',
            'customer_response' => ['nullable', Rule::in(array_keys(self::RESPONSES))],
            'change_seat_count' => 'nullable|integer|min:1|max:100',
            'proposed_refund_amount' => 'nullable|numeric|min:0|max:9999999999.99|regex:/^\d+(?:\.\d{1,2})?$/',
            'proposed_travel_date' => 'nullable|date_format:Y-m-d', 'proposed_bus_time' => 'nullable|date_format:H:i',
            'outcome' => ['sometimes', Rule::in(['finish', 'follow_up', 'record'])], 'resolve_parent' => 'sometimes|boolean',
        ];
        if (!$existing) { $rules['call_date'] = ['sometimes', 'date_format:Y-m-d', 'after_or_equal:' . $this->now()->subDay()->toDateString(), 'before_or_equal:' . $this->now()->toDateString()]; }
        $data = $request->validate($rules);
        if ($request->exists('assigned_to_ids')) {
            $data['assigned_to'] = $data['assigned_to_ids'][0] ?? null;
            unset($data['assigned_to_ids']);
        }
        $merged = array_merge($existing ? $existing->getAttributes() : ['status' => 'new'], $data);
        unset($data['outcome'], $data['resolve_parent']);
        if ($merged['category'] === 'FU' || (in_array($merged['category'], ['RF', 'RS'], true) && !empty($merged['parent_call_id']))) {
            $this->authorizeAccess($request, 'follow-up');
            $this->authorizeAccess($request, 'view-calls');
            if ($merged['category'] !== 'FU') { $this->authorizeAccess($request, 'edit-calls'); }
        }
        if ($existing && $existing->category === 'C' && $merged['category'] !== 'C') {
            $this->authorizeAccess($request, 'view-complaints');
            $this->authorizeAccess($request, 'close-complaints');
            if ($existing->status === 'closed') { $this->authorizeAccess($request, 'reopen-complaints'); }
            if ($existing->status !== 'closed' && ($merged['status'] === 'closed' || $request->outcome === 'finish')) {
                throw ValidationException::withMessages(['category' => 'Close the complaint with remarks before changing its category.']);
            }
        }
        // Linking passenger data is an action too: guessing an ID cannot bypass lookup permission.
        foreach (['ticket_id', 'customer_id'] as $field) {
            if (!empty($merged[$field]) && (int) $merged[$field] !== (int) ($existing->$field ?? 0)) {
                $inherited = in_array($merged['category'], ['FU', 'RF', 'RS'], true) && !empty($merged['parent_call_id'])
                    ? Scope::calls($request)->find($merged['parent_call_id']) : null;
                if (!$inherited || (int) $inherited->$field !== (int) $merged[$field]) { $this->authorizeAccess($request, 'passenger-lookup'); }
            }
        }
        $previousAssignee = (int) ($existing->assigned_to ?? 0);
        $nextAssignee = (int) ($merged['assigned_to'] ?? 0);
        if ($previousAssignee !== $nextAssignee &&
            (($previousAssignee && $previousAssignee !== (int) $request->user()->id) || ($nextAssignee && $nextAssignee !== (int) $request->user()->id))) {
            $this->authorizeAccess($request, 'assign-calls');
        }
        if ($request->exists('assigned_to_ids')) {
            $requested = array_map('intval', $request->assigned_to_ids);
            sort($requested);
            $existingIds = $existing ? $this->assigneeIds($existing) : [];
            if ($requested !== $existingIds && collect(array_merge($requested, $existingIds))->contains(function ($id) use ($request) {
                return (int) $id !== (int) $request->user()->id;
            })) { $this->authorizeAccess($request, 'assign-calls'); }
        }
        $oldCallback = $existing && $existing->callback_at ? $existing->callback_at : null;
        $newCallback = $merged['callback_at'] ?? null;
        // Finishing a call may clear its reminder; scheduling or rescheduling needs a separate grant.
        if ($request->outcome === 'follow_up' || ($newCallback != $oldCallback && !($request->outcome === 'finish' && !$newCallback))) {
            $this->authorizeAccess($request, 'manage-callbacks');
        }
        if ($merged['category'] !== 'GI') { $data['inquiry_topic'] = null; }
        if (!in_array($merged['category'], ['C', 'BK', 'RF', 'RS'], true)) {
            foreach (['complaint_from_city', 'complaint_to_city', 'complaint_bus_time', 'complaint_seat_number'] as $field) { $data[$field] = null; }
        }
        if ($request->outcome === 'record' && !in_array($merged['category'], ['C', 'RF', 'RS'], true)) {
            throw ValidationException::withMessages(['outcome' => 'Record is only available for complaints, refund calls and reschedule calls.']);
        }
        if ($request->outcome === 'finish' && $merged['category'] !== 'C') { $data['status'] = 'closed'; $data['callback_at'] = null; }
        if ($request->outcome === 'follow_up') {
            $request->validate(['callback_at' => 'required|date_format:Y-m-d H:i:s|after:' . $this->now()->format('Y-m-d H:i:s')]);
            if (strlen(preg_replace('/\D/', '', $merged['caller_phone'] ?? '')) < 10) {
                throw ValidationException::withMessages(['caller_phone' => 'Enter a phone number for the callback.']);
            }
            $data['status'] = 'waiting';
            $data['assigned_to'] = $merged['assigned_to'] ?? $request->user()->id;
        }
        if (in_array($merged['category'], ['RF', 'RS'], true)) {
            if (($existing && $existing->category !== $merged['category'] && !$request->filled('customer_response')) || empty($merged['customer_response'])) {
                throw ValidationException::withMessages(['customer_response' => 'Record whether the customer agreed, declined or did not answer.']);
            }
            $data['change_seat_count'] = $merged['change_seat_count'] ?? 1;
            $data['seat_count'] = 0;
            $data[$merged['category'] === 'RF' ? 'proposed_travel_date' : 'proposed_refund_amount'] = null;
            if ($merged['category'] === 'RF') { $data['proposed_bus_time'] = null; }
            // These are call outcomes, never a cancellation, payment or seat change.
            // No answer stays visible until the customer can be reached.
            if ($merged['customer_response'] === 'not_reached') {
                $data['status'] = $existing && $existing->status === 'closed' && $existing->customer_response === 'not_reached' && $request->outcome !== 'follow_up' ? 'closed' : 'waiting';
                $data['assigned_to'] = $data['assigned_to'] ?? $merged['assigned_to'] ?? $request->user()->id;
            } elseif ($request->outcome !== 'follow_up' && (!$existing || $request->filled('outcome') || $request->has('customer_response'))) {
                $data['status'] = 'closed'; $data['callback_at'] = null;
            }
        } else {
            foreach (['customer_response', 'change_seat_count', 'proposed_refund_amount', 'proposed_travel_date', 'proposed_bus_time'] as $field) { $data[$field] = null; }
        }
        if ($request->filled('outcome') && $merged['category'] === 'C' && !trim($merged['remarks'] ?? '')) {
            throw ValidationException::withMessages(['remarks' => 'Describe the complaint.']);
        }
        if ($merged['category'] === 'C') {
            if (($data['status'] ?? $merged['status']) === 'closed' && (!$existing || $existing->category !== 'C' || $existing->status !== 'closed')) {
                throw ValidationException::withMessages(['status' => 'Use Complaints to add closing remarks and close this complaint.']);
            }
            if ($existing && $existing->status === 'closed' && ($data['status'] ?? $merged['status']) !== 'closed') {
                $this->authorizeAccess($request, 'view-complaints');
                $this->authorizeAccess($request, 'reopen-complaints');
                $data['resolution_remarks'] = null; $data['resolved_at'] = null; $data['resolved_by'] = null;
            }
        }
        if ($request->boolean('resolve_parent') && ($merged['category'] !== 'FU' || $request->outcome !== 'finish')) {
            throw ValidationException::withMessages(['resolve_parent' => 'Finish a follow-up call to resolve its earlier call.']);
        }
        $merged = array_merge($merged, $data);
        if (!empty($merged['ticket_id'])) {
            $ticket = Scope::tickets($request)->find($merged['ticket_id']);
            if (!$ticket) { throw ValidationException::withMessages(['ticket_id' => 'Booking is outside your permitted scope.']); }
            if (!empty($merged['customer_id']) && (int) $merged['customer_id'] !== (int) $ticket->customer_id) {
                throw ValidationException::withMessages(['customer_id' => 'Passenger does not match the selected ticket.']);
            }
            $data['customer_id'] = $ticket->customer_id;
            if ($merged['category'] === 'BK') {
                // Updates to notes/status remain possible after the linked booking is later cancelled.
                $relink = !$existing || $existing->category !== 'BK' || (int) $existing->ticket_id !== (int) $ticket->id;
                if ($relink && ($ticket->type !== 'booked' || $ticket->deleted_at !== null)) {
                    throw ValidationException::withMessages(['ticket_id' => 'Choose an active confirmed booking to link.']);
                }
                if ($relink) {
                    $data['seat_count'] = $ticket->invoice_id ? Scope::tickets($request)->whereNull('deleted_at')->where('type', 'booked')->where('invoice_id', $ticket->invoice_id)->count() : 1;
                } else { $data['seat_count'] = $existing->seat_count; }
            }
        } elseif (!empty($merged['customer_id'])) {
            $visible = Customer::where('company_id', $request->user()->company_id)->where('id', $merged['customer_id'])
                ->whereIn('id', Scope::tickets($request)->select('customer_id'))->exists();
            if (!$visible) { throw ValidationException::withMessages(['customer_id' => 'Passenger is outside your permitted scope.']); }
        }
        if ($merged['category'] === 'BK' && empty($merged['ticket_id'])) {
            // Manual call logs have no verified seat count; unlinking clears the old snapshot.
            $data['seat_count'] = 0;
        }
        if (!empty($merged['parent_call_id'])) {
            $parent = Scope::calls($request)->find($merged['parent_call_id']);
            if (!$parent || ($existing && (int) $parent->id >= (int) $existing->id)) {
                throw ValidationException::withMessages(['parent_call_id' => 'Select a visible earlier call.']);
            }
            if (in_array($merged['category'], ['RF', 'RS'], true)) {
                if ($parent->category !== $merged['category']) {
                    throw ValidationException::withMessages(['parent_call_id' => 'Choose an earlier call for the same request type.']);
                }
                if ((!empty($parent->ticket_id) && (int) $parent->ticket_id !== (int) ($merged['ticket_id'] ?? 0))
                    || (!empty($parent->customer_id) && (int) $parent->customer_id !== (int) ($data['customer_id'] ?? $merged['customer_id'] ?? 0))) {
                    throw ValidationException::withMessages(['ticket_id' => 'Keep the passenger and booking from the earlier call.']);
                }
            }
        } elseif ($merged['category'] === 'FU') {
            throw ValidationException::withMessages(['parent_call_id' => 'Follow-up must link to an earlier call.']);
        }
        $assigneeIds = $request->exists('assigned_to_ids') ? $request->assigned_to_ids
            : (!empty($merged['assigned_to']) ? [$merged['assigned_to']] : []);
        foreach ($assigneeIds as $assigneeId) {
            $agent = User::where('company_id', $request->user()->company_id)->where('hide', 0)->find($assigneeId);
            // Assignment must remain readable to the assignee without changing the call's owning terminal.
            $terminal = $existing ? $existing->terminal_id : $request->user()->terminal_id;
            if (!$agent || !Scope::allows($agent, 'call-center') || ((int) $agent->terminal_id !== (int) $terminal && !Scope::allows($agent, 'call-center-all-terminals'))) {
                throw ValidationException::withMessages(['assigned_to' => 'Choose an agent with access to this terminal.']);
            }
            if (!empty($merged['ticket_id']) && $merged['category'] !== 'C') {
                $assigneeRequest = Request::create('/');
                $assigneeRequest->setUserResolver(function () use ($agent) { return $agent; });
                if (!Scope::tickets($assigneeRequest)->where('tickets.id', $merged['ticket_id'])->exists()) {
                    throw ValidationException::withMessages(['assigned_to' => 'Selected agent cannot access this booking.']);
                }
            }
            if ($merged['category'] === 'C' && (!$existing || $existing->category !== 'C' || $previousAssignee !== $nextAssignee || $request->exists('assigned_to_ids'))
                && !Scope::allows($agent, 'call-center-view-complaints')) {
                throw ValidationException::withMessages(['assigned_to' => 'Choose a user with View complaints workspace permission.']);
            }
        }
        if (!empty($merged['callback_at']) && empty($merged['assigned_to'])) {
            $data['assigned_to'] = $request->user()->id;
        }
        return $data;
    }

    private function resolveParent(CallLog $call, Request $request): void
    {
        $agreementFollowup = in_array($call->category, ['RF', 'RS'], true) && $call->parent_call_id
            && in_array($call->customer_response, array_keys(self::RESPONSES), true);
        if (!$request->boolean('resolve_parent') && !$agreementFollowup) { return; }
        $parent = Scope::calls($request)->lockForUpdate()->findOrFail($call->parent_call_id);
        if ($parent->status === 'closed') { return; }
        if ($agreementFollowup && ($parent->category !== $call->category || $parent->customer_response !== 'not_reached')) { return; }
        if ($parent->category === 'C') {
            $this->finishComplaint($parent, $request, $call->remarks ?? '', 'remarks', $call->id);
            return;
        }
        $this->authorizeAccess($request, 'edit-calls');
        if (in_array($parent->category, ['RF', 'RS'], true) && $parent->customer_response === 'not_reached' && !$agreementFollowup) {
            throw ValidationException::withMessages(['resolve_parent' => 'Open the refund or reschedule call and record the customer response first.']);
        }
        // A new attempt supersedes the unanswered attempt, preserving its response.
        $before = $parent->status;
        $callback = $parent->callback_at;
        $parent->update(['status' => 'closed', 'callback_at' => null]);
        $this->audit($parent, $request, 'updated', ['status' => ['from' => $before, 'to' => 'closed'], 'callback_at' => ['from' => $callback, 'to' => null], 'resolved_by_call' => $call->id]);
    }

    private function audit(CallLog $call, Request $request, string $action, array $changes): void
    {
        DB::table('call_center_audits')->insert(['call_id' => $call->id, 'actor_id' => $request->user()->id, 'action' => $action,
            'changes' => json_encode($changes), 'created_at' => $this->now()->format('Y-m-d H:i:s')]);
    }

    private function validateFilters(Request $request, bool $dateRequired = true): void
    {
        $request->validate(['date' => [$dateRequired ? 'required' : 'sometimes', 'date_format:Y-m-d'],
            'shift' => 'nullable|integer|between:1,3', 'terminal_id' => 'nullable|integer|min:0', 'agent_id' => 'nullable|integer|min:1',
            'category' => ['nullable', 'string', Rule::in(array_keys(self::CATEGORIES))], 'status' => ['nullable', 'string', Rule::in(array_keys(self::STATUSES))],
            'search' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1', 'pending_callbacks' => 'nullable|boolean',
            'queue' => $dateRequired ? 'prohibited' : ['nullable', Rule::in(['today', 'callbacks_due', 'open_complaints', 'awaiting_agreement', 'all'])]]);
    }

    private function applyFilters($query, Request $request): void
    {
        foreach (['date' => 'call_date', 'shift' => 'shift', 'category' => 'category', 'status' => 'status', 'agent_id' => 'agent_id'] as $input => $column) {
            if ($input === 'date' && in_array($request->queue, ['callbacks_due', 'open_complaints', 'awaiting_agreement'], true)) { continue; }
            if ($request->filled($input)) { $query->where($column, $request->input($input)); }
        }
    }

    private function reportData(Request $request): array
    {
        $query = Scope::calls($request, true);
        $this->applyFilters($query, $request);
        $calls = $query->with('agent')->orderBy('id')->get();
        $totals = array_fill_keys(array_keys(self::CATEGORIES), 0) + ['total' => 0, 'seats' => 0];
        $rows = [];
        foreach ($calls as $call) {
            $key = $call->agent_id . ':' . $call->shift;
            if (!isset($rows[$key])) { $rows[$key] = array_merge(['agent_id' => $call->agent_id, 'agent_name' => optional($call->agent)->name ?? 'Former agent', 'shift' => $call->shift], $totals); }
            $rows[$key][$call->category]++; $rows[$key]['total']++; $rows[$key]['seats'] += $call->category === 'BK' ? $call->seat_count : 0;
        }
        foreach ($rows as $row) { foreach ($totals as $key => $value) { $totals[$key] += $row[$key]; } }
        return ['rows' => array_values($rows), 'totals' => $totals, 'customer_agreements' => $this->customerAgreements($calls), 'calls' => $calls];
    }

    private function customerAgreements($calls): array
    {
        $result = [];
        foreach (['RF' => 'refund', 'RS' => 'reschedule'] as $category => $key) {
            $selected = $calls->where('category', $category);
            $agreed = $selected->where('customer_response', 'agreed');
            $result[$key] = ['calls' => $selected->count(), 'agreed' => $agreed->count(),
                'declined' => $selected->where('customer_response', 'declined')->count(),
                'not_reached' => $selected->where('customer_response', 'not_reached')->count(),
                'agreed_seats' => (int) $agreed->sum('change_seat_count')];
        }
        return $result;
    }

    public function summary(Request $request)
    {
        $this->authorizeAccess($request, 'shift-report'); $this->validateFilters($request);
        $request->validate(['category' => 'prohibited', 'status' => 'prohibited', 'agent_id' => 'prohibited']);
        $data = $this->reportData($request);
        $tokens = [];
        foreach ([1, 2, 3] as $shift) {
            $tokens[$shift] = $request->filled('shift') && (int) $request->shift !== $shift
                ? null : $this->fingerprintFrom($data['calls']->where('shift', $shift)->values());
        }
        $data['snapshot_tokens'] = (object) $tokens;
        $data['reviews'] = $this->reviews($request, false, $tokens);
        unset($data['calls']);
        return $this->response($data);
    }

    public function dailyReport(Request $request)
    {
        $this->authorizeAccess($request, 'daily-report'); $this->validateFilters($request);
        $request->validate(['shift' => 'prohibited', 'category' => 'prohibited', 'status' => 'prohibited', 'agent_id' => 'prohibited']);
        $data = $this->reportData($request);
        foreach (['C' => 'complaints', 'FU' => 'followups'] as $category => $name) {
            $calls = $data['calls']->where('category', $category);
            $closed = $calls->where('status', 'closed')->count();
            $data[$name] = ['closed' => $closed, 'pending' => $calls->count() - $closed];
        }
        $total = $data['totals']['total'];
        $data['ratios'] = ['booking' => $total ? round($data['totals']['BK'] / $total * 100, 2) : 0,
            'general_information' => $total ? round($data['totals']['GI'] / $total * 100, 2) : 0];
        $data['seat_movements'] = $this->seatMovements($request);
        $data['seat_movements_note'] = 'ERP events on the selected date, not call tallies. Shifted seats use reschedule audit records. Recorded refunds require a cancelled booked ticket with a positive recorded refund; settlement is not verified. Legacy refunds without a recorded amount are excluded.';
        $data['snapshot_token'] = $this->fingerprintFrom($data['calls'], $data['seat_movements']);
        $data['review'] = $this->reviews($request, true, [0 => $data['snapshot_token']])->first();
        unset($data['calls']);
        return $this->response($data);
    }

    private function seatMovements(Request $request): array
    {
        $tickets = Scope::tickets($request)->select('tickets.id');
        $rows = [];
        foreach (['shifted' => ['ticket_reschedules', 'old_ticket_id'], 'refunded' => ['booking_cancels', 'ticket_id']] as $kind => [$table, $ticketField]) {
            $query = DB::table($table . ' as events')->join('tickets', 'tickets.id', '=', 'events.' . $ticketField)
                ->leftJoin('terminals', 'terminals.id', '=', 'tickets.terminal_id')
                ->where('events.company_id', $request->user()->company_id)->whereNull('events.deleted_at')
                ->whereIn('tickets.id', clone $tickets)->whereDate('events.created_at', $request->date);
            if (!Scope::allows($request->user(), 'call-center-supervise')) { $query->where('events.added_by', $request->user()->id); }
            if ($kind === 'refunded') { $query->where('events.type', 'booked')->where('tickets.type', 'canceled')->whereNotNull('tickets.deleted_at')->where('tickets.refund_amount', '>', 0); }
            $counts = $query->select('tickets.terminal_id', 'terminals.name as terminal_name')->selectRaw('COUNT(DISTINCT tickets.id) as seats')
                ->groupBy('tickets.terminal_id', 'terminals.name')->get();
            foreach ($counts as $count) {
                if (!isset($rows[$count->terminal_id])) { $rows[$count->terminal_id] = ['terminal_id' => $count->terminal_id, 'terminal_name' => $count->terminal_name, 'shifted' => 0, 'refunded' => 0]; }
                $rows[$count->terminal_id][$kind] = (int) $count->seats;
            }
        }
        ksort($rows, SORT_NUMERIC);
        return array_values($rows);
    }

    private function fingerprint(Request $request, int $shift = 0): string
    {
        $calls = Scope::calls($request, true)->where('call_date', $request->date)
            ->when($shift, function ($q) use ($shift) { $q->where('shift', $shift); })->orderBy('id')->get();
        return $this->fingerprintFrom($calls, $shift ? null : $this->seatMovements($request));
    }

    private function fingerprintFrom($calls, ?array $movements = null): string
    {
        $payload = $calls->map(function ($call) {
            $attributes = $call->getAttributes();
            // Reviews saved before direction was recorded hashed rows without this column.
            if ($call->call_direction === null) {
                unset($attributes['call_direction']);
            }
            return $attributes;
        })->all();
        if ($movements !== null) { $payload[] = $movements; }
        return hash('sha256', json_encode($payload));
    }

    private function reviews(Request $request, bool $daily, ?array $snapshots = null)
    {
        // Agent-only totals cannot display a supervisor's certification of wider totals.
        if (!Scope::allows($request->user(), 'call-center-supervise')) { return collect(); }
        $query = DB::table('call_center_reviews')->where('company_id', $request->user()->company_id)
            ->where('terminal_id', Scope::terminal($request) ?? 0)->where('date', $request->date);
        $daily ? $query->where('shift', 0) : $query->where('shift', '>', 0);
        if (!$daily && $request->filled('shift')) { $query->where('shift', $request->shift); }
        return $query->orderBy('shift')->get()->map(function ($review) use ($request, $snapshots) {
            $review->reviewer = User::where('company_id', $request->user()->company_id)->find($review->reviewed_by, ['id', 'name']);
            $snapshot = $snapshots === null ? $this->fingerprint($request, (int) $review->shift) : ($snapshots[(int) $review->shift] ?? null);
            $review->stale = $snapshot === null || !hash_equals($review->snapshot_hash, $snapshot);
            unset($review->snapshot_hash);
            return $review;
        });
    }

    public function reviewShift(Request $request) { return $this->saveReview($request, false); }
    public function reviewDaily(Request $request) { return $this->saveReview($request, true); }

    private function saveReview(Request $request, bool $daily)
    {
        $this->authorizeAccess($request, 'review-reports');
        $this->authorizeAccess($request, 'supervise');
        $this->authorizeAccess($request, $daily ? 'daily-report' : 'shift-report');
        $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:' . $this->now()->toDateString(),
            'shift' => [$daily ? 'nullable' : 'required', 'integer', 'between:1,3'], 'terminal_id' => 'nullable|integer|min:0',
            'remarks' => 'nullable|string|max:5000', 'next_day_actions' => 'nullable|string|max:5000',
            'snapshot_token' => 'required|string|size:64']);
        $terminal = Scope::terminal($request) ?? 0;
        if ($terminal) { abort_unless(Terminal::where('company_id', $request->user()->company_id)->where('id', $terminal)->exists(), 422, 'Unknown terminal.'); }
        $shift = $daily ? 0 : (int) $request->shift;
        abort_unless(hash_equals($this->fingerprint($request, $shift), $request->snapshot_token), 409, 'Report changed. Reload it before reviewing.');
        DB::table('call_center_reviews')->updateOrInsert(['company_id' => $request->user()->company_id, 'terminal_id' => $terminal, 'date' => $request->date, 'shift' => $shift], [
            'remarks' => $request->remarks, 'next_day_actions' => $daily ? $request->next_day_actions : null,
            'reviewed_by' => $request->user()->id, 'reviewed_at' => $this->now()->format('Y-m-d H:i:s'),
            'snapshot_hash' => $request->snapshot_token,
        ]);
        return $this->response($this->reviews($request, $daily)->first());
    }
}
