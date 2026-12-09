<?php

namespace App\Console\Commands;

use App\Models\BookingQrPayment;
use Illuminate\Console\Command;

class ListBookingQr extends Command
{
    protected $signature = 'qr:payments {--company=1} {--status= : pending, paid, expired, paid_needs_review, creating, generation_unknown} {--limit=50}';
    protected $description = 'Read-only QR payment audit without credentials or passenger personal data';
    public function handle()
    {
        $rows = BookingQrPayment::where('company_id', (int) $this->option('company'))
            ->when($this->option('status'), function ($query) { $query->where('status', $this->option('status')); })
            ->latest()->limit(max(1, min(500, (int) $this->option('limit'))))->get();
        $this->table(['ID','Order','Amount','Status','Bank code','Tickets','Confirmed','Review'], $rows->map(function ($row) {
            return [$row->id,$row->order_id,$row->amount,$row->status,$row->bank_code,
                implode(',',array_column($row->snapshot['tickets'],'id')), optional($row->bank_confirmed_at)->format('Y-m-d H:i:s'),$row->review_reason];
        })->all());
        return 0;
    }
}
