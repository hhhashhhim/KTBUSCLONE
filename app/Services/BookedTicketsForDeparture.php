<?php

namespace App\Services;

use App\Models\Schedule\ScheduleDetail;
use App\Models\Ticket;

class BookedTicketsForDeparture
{
    public function query(ScheduleDetail $detail)
    {
        return Ticket::query()
            ->where('company_id', $detail->company_id)
            ->where('schedule_id', $detail->schedule_id)
            ->where(function ($query) use ($detail) {
                $query->where('schedule_date', $detail->schedule_date)
                    ->orWhere('schedule_details_id', $detail->id);
            });
    }
}
