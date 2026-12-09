<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingQrPayment extends Model
{
    protected $guarded = [];
    protected $hidden = ['snapshot', 'display_token_hash', 'qr_image'];
    protected $casts = [
        'snapshot' => 'encrypted:array', 'amount' => 'decimal:2',
        'hold_until' => 'datetime', 'last_checked_at' => 'datetime',
        'bank_confirmed_at' => 'datetime', 'paid_at' => 'datetime',
    ];
}
