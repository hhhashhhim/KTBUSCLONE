<?php

namespace App\Http\Controllers\Booking;

use App\Http\Controllers\Controller;
use App\Models\TerminalRescheduleRequest;
use App\Models\Terminal;
use App\Models\City;
use App\Models\Customer;
use App\Services\TerminalRescheduleService;
use App\Support\ReschedulePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TerminalRescheduleController extends Controller
{
    public function index(Request $request)
    {
        ReschedulePermissions::authorize();
        $request->validate(['status' => ['nullable', 'in:pending,approved,rejected,completed'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:50'], 'terminal_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1']]);
        $query = TerminalRescheduleRequest::where('company_id', Auth::user()->company_id);
        $counts = (clone $query)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $status = $request->status ?: 'pending';
        $query->when($status === 'completed', fn ($q) => $q->where('status', '!=', 'pending'), fn ($q) => $q->where('status', $status))
            ->when($request->reference, fn ($q) => $q->where('reference', 'like', '%' . $request->reference . '%'))
            ->when($request->terminal_id, fn ($q) => $q->where('terminal_id', $request->terminal_id))
            ->when($request->from, fn ($q) => $q->whereDate('created_at', '>=', $request->from))
            ->when($request->to, fn ($q) => $q->whereDate('created_at', '<=', $request->to));
        $page = $query->with(['requester:id,name', 'decider:id,name', 'terminal:id,name'])->latest()->paginate(25);
        $cities = City::where('company_id', Auth::user()->company_id)->pluck('name', 'id');
        $customerIds = $page->getCollection()->flatMap(fn ($row) => collect($row->payload['data'])->pluck('dataCustomer'))->unique();
        $customers = Customer::whereIn('id', $customerIds)->pluck('name', 'id');
        $page->getCollection()->transform(function ($row) use ($cities, $customers) {
            $data = $row->toArray();
            unset($data['payload']);
            $data['seats'] = collect($row->payload['data'])->map(function ($item) use ($cities, $customers) {
                $old = $item['dataAll'];
                return ['ticket_id' => $old['id'], 'invoice_id' => $old['invoice_id'], 'passenger' => $customers[$old['customer_id']] ?? 'N/A',
                    'old_seat' => $old['seat_no'], 'new_seat' => $item['selected_seatNo'],
                    'old_route' => ($cities[$old['departure_city_id']] ?? $old['departure_city_id']) . ' → ' . ($cities[$old['destination_city_id']] ?? $old['destination_city_id']),
                    'new_route' => ($cities[$item['dataDepartureCity']] ?? $item['dataDepartureCity']) . ' → ' . ($cities[$item['dataDestination']] ?? $item['dataDestination']),
                    'old_departure' => $old['date'] . ' ' . $old['schedule_time'],
                    'new_departure' => $item['rescheduleDate'] . ' ' . $item['departure_time'],
                    'old_paid' => (float) $old['seat_fare'] - (float) $old['discount'],
                    'new_fare' => $item['selected_seatFare'], 'refund' => $item['refund_amount'] ?? 0, 'reason' => $item['reason'] ?? ''];
            });
            return $data;
        });
        return ['requests' => $page, 'counts' => $counts, 'enabled' => TerminalRescheduleService::enabled(),
            'can_approve' => ReschedulePermissions::allows('approve'), 'can_reject' => ReschedulePermissions::allows('reject'),
            'terminals' => Terminal::where('company_id', Auth::user()->company_id)->orderBy('name')->get(['id', 'name'])];
    }

    public function approve(Request $request)
    {
        ReschedulePermissions::authorize('approve');
        $request->validate(['id' => ['required', 'integer'], 'remarks' => ['nullable', 'string', 'max:1000']]);
        if (!TerminalRescheduleService::enabled()) {
            throw ValidationException::withMessages(['request' => 'Reschedule approvals are disabled. Enable the workflow before approving pending requests.']);
        }
        return DB::transaction(function () use ($request) {
            $record = $this->locked($request->id);
            if ($record->status === 'approved') return ['message' => 'This request was already approved.', 'new_ticket_ids' => $record->new_ticket_ids];
            if ($record->status !== 'pending') throw ValidationException::withMessages(['request' => 'This request has already been rejected.']);
            $terminal = Terminal::where('company_id', $record->company_id)->find($record->terminal_id);
            if (!$terminal || !$terminal->reschedule_allowed) throw ValidationException::withMessages(['terminal' => 'Reschedule requests are no longer allowed for the requesting terminal.']);
            $internal = Request::create('/', 'POST', ['data' => $record->payload['data']]);
            $internal->server->set('REMOTE_ADDR', $request->ip());
            $result = app(BookingController::class)->applyApprovedReschedule($internal);
            $body = $result->getData(true);
            if ($result->getStatusCode() !== 200) {
                throw ValidationException::withMessages($body['errors'] ?? ['request' => 'Approval failed. No tickets were moved.']);
            }
            $record->update(['status' => 'approved', 'decided_by' => Auth::id(), 'decided_at' => now(),
                'decision_reason' => $request->remarks, 'new_ticket_ids' => $body['new_ticket_ids']]);
            app(TerminalRescheduleService::class)->audit($record, 'approved', $request);
            return ['message' => 'Reschedule approved. Tickets have been moved successfully.', 'new_ticket_ids' => $record->new_ticket_ids];
        });
    }

    public function reject(Request $request)
    {
        ReschedulePermissions::authorize('reject');
        $request->validate(['id' => ['required', 'integer'], 'remarks' => ['required', 'string', 'max:1000']]);
        return DB::transaction(function () use ($request) {
            $record = $this->locked($request->id);
            if ($record->status === 'rejected') return ['message' => 'This request was already rejected.'];
            if ($record->status !== 'pending') throw ValidationException::withMessages(['request' => 'An approved request cannot be rejected.']);
            $record->update(['status' => 'rejected', 'decided_by' => Auth::id(), 'decided_at' => now(), 'decision_reason' => trim($request->remarks)]);
            app(TerminalRescheduleService::class)->audit($record, 'rejected', $request);
            return ['message' => 'Request rejected. Original tickets are unchanged.'];
        });
    }

    private function locked($id): TerminalRescheduleRequest
    {
        return TerminalRescheduleRequest::where('company_id', Auth::user()->company_id)->lockForUpdate()->findOrFail($id);
    }
}
