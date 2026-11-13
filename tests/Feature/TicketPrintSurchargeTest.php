<?php

namespace Tests\Feature;

use App\Models\Ticket;
use Tests\TestCase;

class TicketPrintSurchargeTest extends TestCase
{
    private function renderTicket($surcharge, string $label): string
    {
        $ticket = new Ticket([
            'id' => 1,
            'invoice_id' => 100,
            'seat_no' => '6',
            'booked_time' => '2026-11-13 10:22:00',
            'date' => '2026-11-13',
            'schedule_time' => '16:00:00',
        ]);
        $ticket->pdf_departure_date = '2026-11-13';
        $ticket->pdf_departure_time = '04:00 PM';
        $ticket->pdf_base_fare = 10600;
        $ticket->pdf_surcharge = $surcharge;
        $ticket->pdf_discount = 1800;
        $ticket->pdf_total_fare = 8800 + (float) $surcharge;
        $ticket->setRelation('terminal', (object) ['address' => 'Karachi']);
        $ticket->setRelation('customer', (object) ['name' => 'Customer']);
        $ticket->setRelation('busClass', (object) ['name' => 'Business']);
        $ticket->setRelation('departure_city', (object) ['name' => 'Karachi']);
        $ticket->setRelation('destination_city', (object) ['name' => 'Rawalpindi']);

        return view('pdf/pdf', ['data' => [
            'tickets' => [$ticket],
            'format' => (object) [
                'name' => 'Kainat Travels', 'uan' => '03-111-777-333',
                'show_phone' => 1, 'phone' => '03117773333', 'dynamic_label' => 'Phone', 'show_coupen' => 0,
            ],
            'duplicate' => 0,
            'surcharge_label' => $label,
        ]])->render();
    }

    public function test_zero_surcharge_hides_the_entire_row_for_any_label(): void
    {
        foreach ([0, '0.00'] as $amount) {
            $html = $this->renderTicket($amount, 'Fuel Price Adj');
            $this->assertStringNotContainsString('Fuel Price Adj', $html);
            $this->assertStringContainsString('Total Fare', $html);
        }
    }

    public function test_nonzero_surcharge_keeps_the_configured_label_and_amount(): void
    {
        $html = $this->renderTicket(150, 'Custom fare adjustment');
        $this->assertStringContainsString('Custom fare adjustment', $html);
        $this->assertStringContainsString('150', $html);
    }
}
