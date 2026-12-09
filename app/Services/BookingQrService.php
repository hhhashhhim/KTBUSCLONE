<?php

namespace App\Services;

use App\Http\Controllers\Booking\BookingController;
use App\Models\BookingQrPayment;
use App\Models\Ticket;
use App\Models\Schedule\ScheduleDetail;
use App\Models\LoyaltyCard\CardAssign;
use App\Support\BookingPermissions;
use App\Support\BookingTerminalContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookingQrService
{
    private const FIELDS = ['id', 'company_id', 'terminal_id', 'schedule_id', 'schedule_details_id',
        'schedule_date', 'schedule_time', 'schedule_time_exact', 'departure_city_id', 'destination_city_id',
        'seat_no', 'seat_fare', 'discount', 'customer_id', 'invoice_id', 'quota_discount', 'surcharge'];

    public function start(Request $request): BookingQrPayment
    {
        BookingPermissions::authorizeBooking();
        abort_unless(checkForSubmenu('bookings'), 403);
        if (!config('alfalah_qr.enabled') || (int) config('alfalah_qr.company_id') !== (int) Auth::user()->company_id) {
            $this->invalid('QR payments are not enabled for this company.');
        }
        // Sample merchant payments must never turn real production tickets into paid sales.
        if (app()->environment('production') && config('alfalah_qr.environment') !== 'production') {
            $this->invalid('Sandbox QR is for testing only and cannot issue production tickets.');
        }
        app(AlfalahQrClient::class)->assertConfigured();
        $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'selectedSeats' => ['required', 'array', 'min:1', 'max:80'],
            'selectedSeats.*' => ['required', 'distinct'],
            'selectedSeatsClass' => ['required', 'array'], 'selectedSeatsFare' => ['required', 'array'],
            'selectedSeatsFare.*' => ['required', 'numeric', 'min:0'],
            'customerName' => ['required', 'string', 'max:150'],
            'customerCNIC' => ['required', 'string', 'max:20'], 'contact' => ['required', 'string', 'max:20'],
            'totalAmount' => ['required', 'numeric', 'gt:0'], 'totalFare' => ['required', 'numeric', 'gt:0'],
            'pointsUseInput' => ['nullable', 'numeric', 'min:0'],
            'date' => ['required', 'date_format:Y-m-d'], 'departure_time' => ['required', 'date_format:H:i:s'],
            'schedule' => ['required', 'integer'], 'departureCity' => ['required', 'integer'], 'destinationCity' => ['required', 'integer'],
        ]);
        if ($request->flag || $request->has('rc_flag') || $request->type !== 'booked') {
            $this->invalid('Select available seats and Book to create a QR payment. Existing reservations must not be charged again here.');
        }
        $terminal = BookingTerminalContext::resolve($request->terminalId);
        if ($terminal->is_online_terminal) { $this->invalid('QR counter payments require an offline booking terminal.'); }
        $request->merge(['terminalId' => $terminal->id]);
        if (abs(array_sum($request->selectedSeatsFare) - (float) $request->totalFare) > 0.01) {
            $this->invalid('The fare total does not match the selected seats. Refresh the seat map.');
        }
        $lock = Cache::lock('qr-start:'.Auth::user()->company_id.':'.$request->idempotency_key, 60);
        if (!$lock->get()) { $this->invalid('This QR request is already processing. Please check its status.'); }
        try {
            $existing = BookingQrPayment::where('company_id', Auth::user()->company_id)
                ->where('idempotency_key', $request->idempotency_key)->first();
            if ($existing) {
                abort_unless((int) $existing->user_id === (int) Auth::id(), 403);
                if (($existing->snapshot['request_fingerprint'] ?? null) !== $this->fingerprint($request)) {
                    $this->invalid('This request is already linked to another QR booking. Check the existing payment before starting a new sale.');
                }
                return $existing; // Never generate another bank order for a repeated click/HTTP retry.
            }
            $payment = DB::transaction(function () use ($request, $terminal) {
                $account = DB::table('booking_qr_accounts')->where('company_id', Auth::user()->company_id)->first();
                if (!$account || !\App\Models\Account\AccountHead::where('company_id', Auth::user()->company_id)->whereKey($account->account_head_id)->exists()) {
                    $this->invalid('The QR bank account is not installed. Ask your administrator to run qr:install.');
                }
                $departure = \Carbon\Carbon::parse($request->date.' '.$request->departure_time, 'Asia/Karachi');
                if ($departure->isPast()) { $this->invalid('QR payment cannot be started after departure.'); }
                $request->attributes->set('qr_pending', true);
                $request->merge(['transaction_id' => null]);
                $result = app(BookingController::class)->store($request);
                if (!is_array($result) || empty($result['ticket'])) {
                    $errors = $result instanceof \Illuminate\Http\JsonResponse ? $result->getData(true) : [];
                    throw ValidationException::withMessages($errors['errors'] ?? ['qr' => 'Seats could not be reserved. Refresh the seat map.']);
                }
                $tickets = $result['ticket'];
                $pointsUse = $request->attributes->get('qr_points_use');
                if ($pointsUse && $pointsUse['points'] > 0) {
                    $card = CardAssign::where('company_id', Auth::user()->company_id)->whereKey($pointsUse['id'])->lockForUpdate()->first();
                    if (!$card || $card->starting_points < $pointsUse['points']) { $this->invalid('There are not enough loyalty points for this booking.'); }
                }
                if ($tickets->contains(function ($ticket) { return $ticket->seat_fare < $ticket->discount; })) { $this->invalid('A seat discount exceeds its fare.'); }
                if (\App\Models\Schedule\DropSchedule::where('company_id', Auth::user()->company_id)
                    ->where('schedule_id', $request->schedule)->where('schedule_date', $tickets->first()->schedule_date)->where('is_drop', 1)->exists()) {
                    $this->invalid('This departure was dropped. Refresh schedules before collecting payment.');
                }
                $amount = round($tickets->sum('seat_fare') - $tickets->sum('discount'), 2);
                if ($amount <= 0 || abs($amount - (float) $request->totalAmount) > 0.01) {
                    $this->invalid('The payable amount has changed. Refresh the fare before collecting QR payment.');
                }
                $token = Str::random(64);
                $payment = BookingQrPayment::create([
                    'company_id' => Auth::user()->company_id, 'user_id' => Auth::id(), 'terminal_id' => $terminal->id,
                    'account_head_id' => $account->account_head_id, 'idempotency_key' => $request->idempotency_key,
                    'order_id' => 'KTQR'.strtoupper(bin2hex(random_bytes(12))),
                    'transaction_id' => (string) random_int(100000000000000, 999999999999999),
                    'environment' => config('alfalah_qr.environment'), 'merchant_id' => config('alfalah_qr.merchant_id'),
                    'bank_terminal_id' => config('alfalah_qr.terminal_id'), 'transaction_date' => now('Asia/Karachi')->format('Ymd'),
                    'amount' => $amount, 'status' => 'creating', 'display_token_hash' => hash('sha256', $token),
                    'hold_until' => now()->addMinutes(max(1, min(30, config('alfalah_qr.hold_minutes'))))->min($departure),
                    'snapshot' => [
                        'display_token' => $token,
                        'request_fingerprint' => $this->fingerprint($request),
                        'tickets' => $tickets->map(function ($ticket) { return $ticket->only(self::FIELDS); })->all(),
                        'points_use' => $request->attributes->get('qr_points_use'),
                        'points_earn' => $request->attributes->get('qr_points_earn'),
                    ],
                ]);
                Ticket::whereIn('id', $tickets->pluck('id'))->update(['qr_payment_id' => $payment->id, 'payment_method' => 'qr']);
                return $payment;
            });
            try {
                $result = app(AlfalahQrClient::class)->generate($payment->transaction_id, $payment->order_id, $payment->amount);
                $code = (string) ($result['responseCode'] ?? 'unknown');
                $image = $this->image($result['qrCode'] ?? null);
                BookingQrPayment::whereKey($payment->id)->where('status', 'creating')->update(['bank_code' => substr($code, 0, 16),
                    'status' => $code === '00' && $image ? 'pending' : 'generation_unknown', 'qr_image' => $image]);
            } catch (\Throwable $e) {
                // Do not log exception bodies: HTTP exceptions can include bank credentials.
                Log::warning('QR generation unavailable', ['payment_id' => $payment->id, 'exception_class' => get_class($e)]);
                BookingQrPayment::whereKey($payment->id)->where('status', 'creating')->update(['status' => 'generation_unknown']);
            }
            return $payment->fresh();
        } finally { $lock->release(); }
    }

    private function image($image): ?string
    {
        if (!is_string($image) || strlen($image) > 2000000) { return null; }
        $image = preg_replace('#^data:image/(png|jpeg);base64,#i', '', $image);
        $decoded = base64_decode($image, true);
        $info = $decoded === false ? false : @getimagesizefromstring($decoded);
        if (!$info || !in_array($info['mime'], ['image/png', 'image/jpeg'], true)) { return null; }
        return 'data:'.$info['mime'].';base64,'.base64_encode($decoded);
    }

    public function check(BookingQrPayment $payment): BookingQrPayment
    {
        if (in_array($payment->status, ['paid', 'paid_needs_review'], true)) { return $payment; }
        $lock = Cache::lock('qr-check:'.$payment->id, 60);
        if (!$lock->get()) { return $payment->fresh(); }
        try {
            $payment->refresh();
            if ($payment->last_checked_at && $payment->last_checked_at->gt(now()->subSeconds(8))) { return $payment; }
            if ((int) $payment->company_id !== (int) config('alfalah_qr.company_id') || $payment->environment !== config('alfalah_qr.environment')
                || $payment->merchant_id !== (string) config('alfalah_qr.merchant_id')
                || $payment->bank_terminal_id !== (string) config('alfalah_qr.terminal_id')) {
                Log::warning('QR configuration does not match stored payment', ['payment_id' => $payment->id]);
                return $payment;
            }
            $payment->update(['last_checked_at' => now()]);
            try {
                $response = app(AlfalahQrClient::class)->status($payment->order_id, $payment->transaction_date);
                // A QR created before midnight may be paid after midnight. The order is
                // immutable; query the bank's payment date too, without generating a new order.
                $today = now('Asia/Karachi')->format('Ymd');
                if (($response['responseCode'] ?? null) === '01' && $today !== $payment->transaction_date) {
                    $response = app(AlfalahQrClient::class)->status($payment->order_id, $today);
                }
            } catch (\Throwable $e) {
                Log::warning('QR confirmation unavailable', ['payment_id' => $payment->id, 'exception_class' => get_class($e)]);
                return $payment; // A timeout is never payment success or proof of failure.
            }
            $code = $response['responseCode'] ?? null;
            $payment->update(['bank_code' => substr((string) $code, 0, 16)]);
            if ($code === '00') { return $this->confirm($payment); }
            // Only expire after an authoritative NOT FOUND/FAILED response, not on network/auth errors.
            if (in_array($code, ['01', '02', '10'], true) && $payment->hold_until->isPast()) { $this->expire($payment); }
            return $payment->fresh();
        } finally { $lock->release(); }
    }

    private function confirm(BookingQrPayment $payment): BookingQrPayment
    {
        try {
            $result = DB::transaction(function () use ($payment) {
                $payment = BookingQrPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
                if (in_array($payment->status, ['paid', 'paid_needs_review'], true)) { return $payment; }
                $snapshot = $payment->snapshot;
                $saved = collect($snapshot['tickets']);
                $detail = ScheduleDetail::where('company_id', $payment->company_id)->whereKey($saved->first()['schedule_details_id'])->first();
                if (!$detail || $payment->hold_until->isPast()) { $this->invalid('Payment received after the booking hold or departure changed.'); }
                $context = app(ScheduleQuotaService::class)->context($detail, true);
                if (\App\Models\Schedule\DropSchedule::where('company_id', $payment->company_id)
                    ->where('schedule_id', $detail->schedule_id)->where('schedule_date', $detail->schedule_date)->where('is_drop', 1)->exists()) {
                    $this->invalid('The departure was dropped while payment was pending.');
                }
                $tickets = Ticket::where('company_id', $payment->company_id)->where('qr_payment_id', $payment->id)->lockForUpdate()->get();
                if ($tickets->count() !== $saved->count()) { $this->invalid('A reserved ticket is missing or cancelled.'); }
                foreach ($tickets as $ticket) {
                    $original = $saved->firstWhere('id', $ticket->id);
                    if ($ticket->type !== 'advance booking' || !$original || $ticket->only(self::FIELDS) != $original) {
                        $this->invalid('A reserved ticket was changed before payment confirmation.');
                    }
                }
                $from = array_search($detail->departure_id, $context['cities'], false);
                $to = array_search($detail->destination_id, $context['cities'], false);
                if ($from === false || $to === false || $from >= $to) { $this->invalid('The journey route changed.'); }
                $others = Ticket::where('company_id', $payment->company_id)->where('schedule_id', $detail->schedule_id)
                    ->where('schedule_date', $detail->schedule_date)->whereNotIn('id', $tickets->pluck('id'))->lockForUpdate()->get();
                $seatKeys = $tickets->pluck('seat_no')->map([\App\Support\SeatNumber::class, 'normalize'])->all();
                foreach ($others as $other) {
                    if (!in_array(\App\Support\SeatNumber::normalize($other->seat_no), $seatKeys, true)) { continue; }
                    $start = array_search($other->departure_city_id, $context['cities'], false);
                    $end = array_search($other->destination_city_id, $context['cities'], false);
                    if ($start === false || $end === false || ($start < $to && $end > $from)) { $this->invalid('A seat now has a conflicting booking.'); }
                }
                if (abs(round($tickets->sum('seat_fare') - $tickets->sum('discount'), 2) - (float) $payment->amount) > 0.001) {
                    $this->invalid('The ticket amount no longer matches the bank order.');
                }
                app(ScheduleQuotaService::class)->assertAvailable($detail, $tickets->pluck('seat_no')->all(), $tickets->pluck('id')->all());
                foreach (['points_use' => -1, 'points_earn' => 1] as $field => $sign) {
                    $change = $snapshot[$field] ?? null;
                    if (!$change || $change['points'] <= 0) { continue; }
                    $card = CardAssign::where('company_id', $payment->company_id)->whereKey($change['id'])->lockForUpdate()->first();
                    if (!$card || ($sign < 0 && $card->starting_points < $change['points'])) {
                        $this->invalid('Loyalty points changed while payment was pending.');
                    }
                    $card->increment('starting_points', $sign * $change['points']);
                }
                foreach ($tickets as $ticket) {
                    $ticket->update(['type' => 'booked', 'transaction_id' => $payment->order_id, 'booked_time' => now()]);
                    \App\Models\Booking\TicketIsPartial::where('ticket_id', $ticket->id)->where('company_id', $payment->company_id)->update(['type' => 'booked']);
                }
                $payment->update(['status' => 'paid', 'bank_confirmed_at' => now(), 'paid_at' => now(), 'review_reason' => null]);
                return $payment;
            });
            if ($result->status === 'paid') {
                foreach ($result->snapshot['tickets'] as $ticket) {
                    if (app()->runningInConsole()) \App\Jobs\VerifyTravelEyeTicket::dispatch($ticket['id']);
                    else \App\Jobs\VerifyTravelEyeTicket::dispatchAfterResponse($ticket['id']);
                }
            }
            return $result;
        } catch (\Throwable $e) {
            // The bank received money, but booking failed. Never retry charging or print a paid ticket.
            Log::error('QR paid booking requires review', ['payment_id' => $payment->id, 'exception_class' => get_class($e)]);
            $payment->refresh();
            if ($payment->status !== 'paid') {
                $payment->update(['status' => 'paid_needs_review', 'bank_confirmed_at' => now(),
                    'review_reason' => $e instanceof ValidationException ? substr(collect($e->errors())->flatten()->implode(' '), 0, 240) : 'Payment received; ticket confirmation requires Accounts review.']);
            }
            return $payment;
        }
    }

    private function expire(BookingQrPayment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $payment = BookingQrPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (in_array($payment->status, ['paid', 'paid_needs_review', 'expired'], true)) { return; }
            $tickets = Ticket::where('company_id', $payment->company_id)->where('qr_payment_id', $payment->id)
                ->where('type', 'advance booking')->lockForUpdate()->get();
            foreach ($tickets as $ticket) {
                \App\Models\Booking\BookingCancel::create(['company_id' => $ticket->company_id, 'ticket_id' => $ticket->id,
                    'percentage' => 0, 'reason' => 'QR hold expired; bank has not confirmed payment', 'type' => 'advance booking', 'added_by' => $payment->user_id]);
                $ticket->update(['type' => 'canceled']); $ticket->delete();
            }
            $payment->update(['status' => 'expired']);
        });
    }

    public function displayData(BookingQrPayment $payment): array
    {
        $messages = [
            'creating' => 'Preparing QR payment. Please wait.', 'pending' => 'Waiting for bank confirmation. Do not pay twice.',
            'generation_unknown' => 'The bank has not returned a QR image. Do not create another payment; ask staff to check this reference.',
            'paid' => 'Payment confirmed by Bank Alfalah. Your tickets are booked.',
            'paid_needs_review' => 'Payment received. Ticket confirmation needs staff review. Do not pay again.',
            'expired' => 'This payment window has expired. Do not scan or pay. If already debited, contact staff with this reference.',
        ];
        $verificationError = $payment->status === 'pending' && in_array($payment->bank_code, ['04', '05'], true);
        return ['id' => $payment->id, 'order_id' => $payment->order_id, 'amount' => $payment->amount,
            'status' => $payment->status, 'message' => $verificationError ? 'Bank verification needs staff assistance. Please do not pay again.' : ($messages[$payment->status] ?? 'Please contact staff.'),
            'sandbox' => $payment->environment !== 'production', 'hold_until' => $payment->hold_until->toIso8601String(),
            'confirmed_at' => optional($payment->paid_at)->toIso8601String(),
            'qr_image' => !$verificationError && $payment->status === 'pending' && $payment->hold_until->isFuture() ? $payment->qr_image : null];
    }

    private function invalid(string $message): void { throw ValidationException::withMessages(['qr' => $message]); }

    private function fingerprint(Request $request): string
    {
        $values = [];
        foreach (['terminalId','schedule','date','departure_time','departureCity','destinationCity','selectedSeats',
            'selectedSeatsClass','selectedSeatsFare','customerCNIC','customerName','contact','gender','totalFare','totalAmount',
            'discount','pointsCardId','pointsUseInput','discountCardId','usagePoints','usageDiscount'] as $field) {
            $values[$field] = $request->input($field);
        }
        return hash('sha256', json_encode($values));
    }
}
