<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class TicketPaymentMethod
{
    public static function filter($query, $method)
    {
        if (!$method || $method === 'all') { return $query; }
        if (!in_array($method, ['qr', 'cash'], true)) {
            throw ValidationException::withMessages(['payment_method' => 'Choose All, Cash or QR.']);
        }
        // Old rows have no method: offline sales retain their existing Cash classification.
        if (!Schema::hasColumn('tickets', 'payment_method')) {
            return $method === 'qr' ? $query->whereRaw('1 = 0') : $query->where('online_terminal', 0);
        }
        return $method === 'qr' ? $query->where('payment_method', 'qr') : $query
            ->where(function ($q) { $q->whereNull('payment_method')->orWhere('payment_method', 'cash'); })
            ->where(function ($q) { $q->whereNull('online_terminal')->orWhere('online_terminal', 0); });
    }
}
