<?php

namespace App\Support;

use App\Models\Ticket;

class AdvanceSalesDepartureTime
{
    public static function forTicket(Ticket $ticket): ?string
    {
        if (!$ticket->schedule_date) {
            return null;
        }

        // Older tickets may not have schedule_time_exact. Keep their actual
        // ticket departure time instead of treating them as midnight trips.
        $time = $ticket->schedule_time_exact ?: $ticket->schedule_time ?: '00:00:00';
        $timestamp = strtotime($ticket->schedule_date . ' ' . $time);

        return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
    }
}
