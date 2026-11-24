<?php

namespace Tests\Feature;

use App\Http\Controllers\Booking\BookingController;
use App\Models\User;
use App\Support\BookingTerminalContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BookingTerminalContextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Carbon::setTestNow('2026-11-24 10:00:00');
        $this->table('roles', [], ['permissions']);
        $this->table('terminals', ['company_id', 'hide', 'advance_booking'], ['name', 'available_seats']);
        $this->table('schedule_projection_syncs', ['company_id'], ['synced_at', 'window_start', 'window_end']);
        $this->table('schedules', ['company_id', 'route_id', 'bus_class_id', 'discount_id', 'surcharge_id', 'hide', 'intermediate_quota'], ['name', 'time', 'quota_exempt_routes']);
        $this->table('schedule_details', ['company_id', 'schedule_id', 'departure_id', 'destination_id', 'bus_class_id'], ['schedule_date', 'departure_date', 'departure_time']);
        $this->table('schedule_terminal_visibilities', ['company_id', 'terminal_id', 'schedule_id', 'visibility']);
        $this->table('terminal_time_differences', ['company_id', 'terminal_id', 'route_id', 'time_difference']);
        $this->table('terminal_visibilities', ['route_id', 'departure_city_id', 'destination_city_id', 'booking_minutes']);
        $this->table('bus_classes', [], ['name', 'seat_map']);
        $this->table('routes', [], ['name']);
        $this->table('routes_fares', ['route_id', 'departure_city_id', 'destination_city_id']);
        $this->table('fare_classes', ['company_id', 'is_active'], ['name', 'color']);
        $this->table('fare_tables', ['company_id', 'from_city_id', 'to_city_id', 'fare_class', 'fare']);
        $this->table('discounts', ['is_active', 'percentage', 'flat'], ['type']);
        $this->table('surcharges', ['is_active', 'percentage', 'flat'], ['type']);
        $this->table('schedule_terminal_discounts', ['discount_id', 'terminal_id']);
        $this->table('terminal_discounts', ['terminal_id', 'route_id', 'discount'], ['start_date', 'end_date']);
        $this->table('tickets', ['company_id', 'schedule_id', 'schedule_details_id', 'bus_id'], ['schedule_date']);
        $this->table('ticket_closings', ['company_id', 'schedule_id', 'bus_id'], ['schedule_date']);

        $this->permissions(true);
        Auth::setUser((new User)->forceFill(['id' => 50, 'company_id' => 1, 'role_id' => 1, 'terminal_id' => 1, 'check_allowed_seats' => 1]));
        foreach ([[1, 1, 0, 2], [2, 1, 0, 30], [3, 2, 0, 30], [4, 1, 1, 30]] as [$id, $company, $hide, $days]) {
            DB::table('terminals')->insert(['id' => $id, 'company_id' => $company, 'hide' => $hide, 'advance_booking' => $days, 'name' => 'Terminal '.$id, 'available_seats' => $id === 1 ? '1,2' : '3,4']);
        }
        DB::table('schedules')->insert(['id' => 1, 'company_id' => 1, 'route_id' => 1, 'bus_class_id' => 1, 'discount_id' => 1, 'hide' => 0, 'name' => 'Test trip', 'time' => '23:30:00']);
        DB::table('schedule_details')->insert(['id' => 10, 'company_id' => 1, 'schedule_id' => 1, 'departure_id' => 2, 'destination_id' => 3, 'bus_class_id' => 1, 'schedule_date' => '2026-11-25', 'departure_date' => '2026-11-25', 'departure_time' => '23:30:00']);
        foreach ([1, 2] as $id) {
            DB::table('schedule_terminal_visibilities')->insert(['company_id' => 1, 'terminal_id' => $id, 'schedule_id' => 1, 'visibility' => 1]);
            DB::table('terminal_time_differences')->insert(['company_id' => 1, 'terminal_id' => $id, 'route_id' => 1, 'time_difference' => $id === 1 ? -90 : 60]);
        }
        DB::table('bus_classes')->insert(['id' => 1, 'name' => 'Executive', 'seat_map' => json_encode([[['reserved' => true, 'type' => 0, 'class' => 1, 'seatNo' => '3']]])]);
        DB::table('routes')->insert(['id' => 1, 'name' => 'Sukkur-Karachi']);
        DB::table('routes_fares')->insert(['route_id' => 1, 'departure_city_id' => 2, 'destination_city_id' => 3]);
        DB::table('fare_classes')->insert(['id' => 1, 'company_id' => 1, 'is_active' => 1, 'name' => 'Executive', 'color' => 'green']);
        DB::table('fare_tables')->insert(['company_id' => 1, 'from_city_id' => 2, 'to_city_id' => 3, 'fare_class' => 1, 'fare' => 2000]);
        DB::table('discounts')->insert(['id' => 1, 'is_active' => 1, 'type' => 'percentage', 'percentage' => 10]);
        DB::table('schedule_terminal_discounts')->insert(['discount_id' => 1, 'terminal_id' => 1]);
        DB::table('terminal_discounts')->insert(['terminal_id' => 1, 'route_id' => 1, 'discount' => 5, 'start_date' => '2026-11-01', 'end_date' => '2026-12-31']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('sqlite');
        parent::tearDown();
    }

    private function table($name, $ints = [], $strings = []): void
    {
        Schema::create($name, function (Blueprint $t) use ($ints, $strings) {
            $t->id();
            foreach ($ints as $column) $t->integer($column)->nullable();
            foreach ($strings as $column) $t->text($column)->nullable();
            $t->timestamps(); $t->softDeletes();
        });
    }

    private function permissions($allow): void
    {
        DB::table('roles')->updateOrInsert(['id' => 1], ['permissions' => json_encode([['allow' => true, 'childs' => [
            ['name' => 'bookings', 'allow' => true, 'buttons' => [['name' => 'terminal-id', 'allow' => $allow]]],
        ]]])]);
    }

    private function schedules($terminal, $date = '2026-11-25')
    {
        return collect(app(BookingController::class)->fetchSpecificSchedule(new Request([
            'terminal' => $terminal, 'date' => $date, 'departure_city_id' => 2, 'destination_city_id' => 3,
        ])))->values();
    }

    public function test_selected_terminal_controls_time_horizon_and_visibility_without_mutating_the_trip(): void
    {
        $this->assertSame('10:00 PM', $this->schedules(1)[0]->departure_time);
        $selected = $this->schedules(2)[0];
        $this->assertSame('12:30 AM', $selected->departure_time);
        $this->assertSame('11/26/2026', $selected->departure_date);
        $this->assertSame('23:30:00', $selected->departure_city_time);
        $this->assertSame('23:30:00', DB::table('schedule_details')->value('departure_time'));
        $this->assertEquals(1, Auth::user()->terminal_id);
        $this->assertEquals(50, Auth::id());
        DB::table('schedule_details')->update(['departure_date' => '2026-12-04']);
        $this->assertCount(0, $this->schedules(1, '2026-12-04'));
        $this->assertCount(1, $this->schedules(2, '2026-12-04'));
        DB::table('schedule_terminal_visibilities')->where('terminal_id', 2)->update(['visibility' => 0]);
        $this->assertCount(0, $this->schedules(2, '2026-12-04'));
    }

    public function test_selected_terminal_controls_fares_discount_summary_and_allowed_seats(): void
    {
        $controller = app(BookingController::class);
        $params = ['id' => 1, 'schedule_detail_id' => 10, 'schedule_id' => 1, 'date' => '2026-11-25', 'departureCity' => 2, 'destinationCity' => 3];
        $own = $controller->selected(new Request($params + ['dropTerminal' => 1]));
        $other = $controller->selected(new Request($params + ['dropTerminal' => 2]));
        $this->assertEquals(1700, $own->bus_class->seat_map[0][0]['fare']);
        $this->assertEquals(2000, $other->bus_class->seat_map[0][0]['fare']);
        $this->assertSame('23:30:00', $other->selected_departure_time);
        $this->assertNull($controller->fetchScheduleSurchargeDiscount(new Request($params + ['dropTerminal' => 2]))->discount);
        $this->assertNotNull($controller->fetchScheduleSurchargeDiscount(new Request($params + ['dropTerminal' => 1]))->discount);
        $this->assertNull($controller->fetchTerminalDiscount(new Request($params + ['dropTerminal' => 2])));
        $this->assertSame([3, 4], $controller->terminalSeats(new Request(['terminal_id' => 2])));
        DB::table('terminal_discounts')->insert(['terminal_id' => 2, 'route_id' => 1, 'discount' => 20, 'start_date' => '2026-11-01', 'end_date' => '2026-12-31']);
        $this->assertEquals(1600, $controller->selected(new Request($params + ['dropTerminal' => 2]))->bus_class->seat_map[0][0]['fare']);
    }

    public function test_missing_selection_uses_assigned_terminal(): void
    {
        $this->assertEquals(1, BookingTerminalContext::resolve()->id);
        $this->assertEquals(1, BookingTerminalContext::resolve(0)->id);
    }

    public function test_other_company_hidden_and_missing_terminals_are_rejected(): void
    {
        foreach ([3, 4, 999] as $id) {
            try {
                BookingTerminalContext::resolve($id);
                $this->fail('Invalid terminal accepted.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('terminal', $e->errors());
            }
        }
    }

    public function test_switching_requires_terminal_selection_permission(): void
    {
        $this->permissions(false);
        $this->assertEquals(1, BookingTerminalContext::resolve(1)->id);
        $this->expectException(HttpException::class);
        BookingTerminalContext::resolve(2);
    }
}
