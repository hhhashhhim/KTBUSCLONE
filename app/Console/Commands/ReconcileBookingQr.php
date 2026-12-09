<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\BookingQrPayment;
use App\Services\BookingQrService;

class ReconcileBookingQr extends Command
{
    protected $signature = 'qr:reconcile {--id= : Recheck one payment, including older unresolved orders}';
    protected $description = 'Verify pending QR orders with Bank Alfalah; reconcile late payments without charging again';

    public function handle(BookingQrService $service)
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('booking_qr_payments')) { return 0; }
        $query = BookingQrPayment::whereNotIn('status', ['paid', 'paid_needs_review']);
        if ($this->option('id')) $query->whereKey($this->option('id'));
        else $query->where('created_at', '>=', now()->subDays(7))->where(function ($q) {
            $q->where('status', '!=', 'expired')->orWhereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subHour());
        });
        $query->orderBy('id')->chunkById(50, function ($payments) use ($service) {
            foreach ($payments as $payment) {
                try { $result = $service->check($payment); $this->line($result->id.' '.$result->order_id.' '.$result->status); }
                catch (\Throwable $e) { $this->error('Unable to check payment '.$payment->id.' ('.class_basename($e).').'); }
            }
        });
        return 0;
    }
}
