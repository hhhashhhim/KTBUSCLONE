<?php

namespace App\Http\Controllers\Booking;

use App\Http\Controllers\Controller;
use App\Models\BookingQrPayment;
use App\Models\Ticket;
use App\Services\BookingQrService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class BookingQrController extends Controller
{
    public function options()
    {
        abort_unless(checkForSubmenu('bookings'), 403);
        $enabled = config('alfalah_qr.enabled') && Schema::hasTable('booking_qr_payments')
            && (int) config('alfalah_qr.company_id') === (int) Auth::user()->company_id
            && \App\Support\BookingPermissions::canBook();
        $pending = Schema::hasTable('booking_qr_payments') ? $this->accessiblePayments()
            ->where(function ($query) {
                $query->whereIn('status', ['creating', 'pending', 'generation_unknown', 'paid_needs_review'])
                    ->orWhere('updated_at', '>=', now()->subDay());
            })->orderByRaw("CASE WHEN status IN ('paid', 'expired') THEN 1 ELSE 0 END")
            ->latest()->limit(20)->get()->map(function ($payment) { return $this->staffData($payment); }) : [];
        return ['enabled' => (bool) $enabled, 'pending' => $pending];
    }

    public function start(Request $request, BookingQrService $service)
    {
        return $this->staffData($service->start($request));
    }

    public function status(Request $request, BookingQrService $service)
    {
        abort_unless(checkForSubmenu('bookings'), 403);
        // Payment ownership, not a user-supplied terminal, controls access.
        $payment = $this->accessiblePayments()
            ->whereKey($request->input('id'))->firstOrFail();
        return $this->staffData($service->check($payment));
    }

    private function staffData(BookingQrPayment $payment): array
    {
        $data = app(BookingQrService::class)->displayData($payment);
        unset($data['qr_image']);
        $data['display_url'] = route('booking-qr.display', ['token' => $payment->snapshot['display_token']]);
        $data['review_reason'] = $payment->review_reason;
        $data['ids'] = $payment->status === 'paid' ? implode('-', array_column($payment->snapshot['tickets'], 'id')) : null;
        return $data;
    }

    private function accessiblePayments()
    {
        $user = Auth::user();
        $role = \App\Models\admin\Role::find($user->role_id);
        $admin = $user->is_super_admin || ($role && (int) $role->company_id === (int) $user->company_id
            && \App\Support\CallCenterPermissions::isAdminRole($role->name));
        return BookingQrPayment::where('company_id', $user->company_id)
            ->when(!$admin, function ($query) use ($user) { $query->where('user_id', $user->id); });
    }

    public function display(string $token)
    {
        $payment = $this->byToken($token);
        return response()->view('booking.qr-payment', ['payment' => app(BookingQrService::class)->displayData($payment), 'token' => $token])
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')
            ->header('X-Frame-Options', 'DENY')->header('X-Content-Type-Options', 'nosniff');
    }

    public function displayStatus(string $token, BookingQrService $service)
    {
        return response()->json($service->displayData($service->check($this->byToken($token))))
            ->header('Cache-Control', 'no-store, private');
    }

    private function byToken(string $token): BookingQrPayment
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{64}$/', $token), 404);
        return BookingQrPayment::where('display_token_hash', hash('sha256', $token))
            ->where('created_at', '>=', now()->subDays(7))->firstOrFail();
    }

    public function notification(Request $request, BookingQrService $service)
    {
        // The supplied spec does not define a verifiable push-signature sequence.
        // Authenticate the wake-up signal, then independently ask the bank. Never trust push "success".
        abort_unless(config('alfalah_qr.password')
            && hash_equals((string) config('alfalah_qr.user_id'), (string) $request->input('UserId'))
            && hash_equals((string) config('alfalah_qr.password'), (string) $request->input('Password'))
            && hash_equals((string) config('alfalah_qr.terminal_id'), (string) $request->input('TerminalID')), 403);
        $payment = BookingQrPayment::where('company_id', config('alfalah_qr.company_id'))
            ->where('order_id', $request->input('OrderID'))->firstOrFail();
        abort_unless(is_numeric($request->input('TransactionAmount'))
            && abs((float) $request->input('TransactionAmount') - (float) $payment->amount) < 0.001, 422);
        $service->check($payment);
        return ['StatusCode' => '00', 'StatusDescription' => 'Notification received'];
    }
}
