<?php

namespace Tests\Unit;

use App\Models\Ticket;
use App\Support\AdvanceSalesDepartureTime;
use PHPUnit\Framework\TestCase;

class AdvanceSalesDepartureTimeTest extends TestCase
{
    public function test_report_prefers_the_original_trip_time_and_falls_back_to_ticket_departure_time(): void
    {
        $withExactTime = new Ticket([
            'schedule_date' => '2026-11-22',
            'schedule_time_exact' => '21:00:00',
            'schedule_time' => '02:00:00',
        ]);
        $olderTicket = new Ticket([
            'schedule_date' => '2026-11-22',
            'schedule_time' => '21:00:00',
        ]);

        $this->assertSame('2026-11-22 21:00:00', AdvanceSalesDepartureTime::forTicket($withExactTime));
        $this->assertSame('2026-11-22 21:00:00', AdvanceSalesDepartureTime::forTicket($olderTicket));
        $this->assertNull(AdvanceSalesDepartureTime::forTicket(new Ticket(['schedule_time' => '21:00:00'])));
    }
}
