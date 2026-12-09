<?php

namespace Tests\Feature;

use App\Http\Controllers\Booking\BookingController;
use App\Http\Controllers\Booking\TerminalRescheduleController;
use App\Models\Ticket;
use App\Models\User;
use App\Models\TerminalRescheduleRequest;
use App\Support\ReschedulePermissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TerminalRescheduleRequestsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'reschedule_test', 'database.connections.reschedule_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ], 'services.terminal_reschedules.approval_enabled' => true, 'cache.default' => 'array']);
        DB::purge('reschedule_test'); DB::setDefaultConnection('reschedule_test'); Schema::clearResolvedInstance('db.schema');
        Carbon::setTestNow('2030-01-01 10:00:00'); Cache::flush();
        $tables = [
            'companies' => ['name', 'modules', 'whatsapp_auth_key'],
            'roles' => ['name', 'company_id', 'permissions'],
            'users' => ['name', 'company_id', 'role_id', 'terminal_id', 'is_super_admin'],
            'terminals' => ['name', 'company_id', 'is_online_terminal', 'send_message'],
            'tickets' => array_diff((new Ticket())->getFillable(), ['id', 'created_at', 'updated_at', 'deleted_at']),
            'schedules' => ['company_id', 'route_id', 'bus_class_id', 'time', 'intermediate_quota', 'quota_exempt_routes'],
            'routes' => ['name'], 'routes_fares' => ['company_id', 'route_id', 'departure_city_id', 'destination_city_id'],
            'cities' => ['company_id', 'name'], 'customers' => ['name'],
            'schedule_details' => ['company_id', 'schedule_id', 'departure_id', 'destination_id', 'schedule_date', 'departure_date', 'departure_time', 'bus_class_id'],
            'bus_classes' => ['company_id', 'seat_map'],
            'drop_schedules' => ['company_id', 'schedule_id', 'schedule_date', 'is_drop'],
            'ticket_closings' => ['company_id', 'schedule_id', 'schedule_date', 'schedule_start', 'schedule_end', 'schedule_time', 'bus_id', 'ticket_merge_id'],
            'ticket_e_l_t_s' => ['company_id', 'ticket_id'],
            'ticket_reschedules' => ['company_id', 'old_ticket_id', 'new_ticket_id', 'schedule_id', 'reSchedule_id', 'customer_id', 'date', 'reschedule_date', 'departure_city_id', 'reschedule_departure_city_id', 'reschedule_destination_city_id', 'destination_city_id', 'reason', 'added_by'],
            'reschedule_extra_amounts' => ['company_id', 'old_ticket_id', 'old_seat_no', 'new_seat_no', 'old_seat_class', 'new_seat_class', 'old_seat_fare', 'new_seat_fare', 'type', 'diff_amount', 'old_departure_city_id', 'new_departure_city_id', 'old_destination_city_id', 'new_destination_city_id', 'old_schedule_id', 'new_schedule_id', 'old_booking_date', 'new_booking_date'],
            'activity_logs' => ['company_id', 'activity_by', 'message', 'requested_host'],
        ];
        foreach ($tables as $name => $columns) Schema::create($name, function (Blueprint $t) use ($columns) {
            $t->increments('id'); foreach (array_unique($columns) as $column) $t->text($column)->nullable(); $t->timestamps(); $t->softDeletes();
        });
        DB::table('companies')->insert(['id' => 1, 'name' => 'Test', 'modules' => json_encode([['name' => 'ticketing', 'allow' => true, 'childs' => []]])]);
        $permissions = [['name' => 'ticketing', 'allow' => true, 'childs' => [
            ['name' => 'bookings', 'allow' => true, 'buttons' => [['name' => 'reschedule-seats', 'allow' => true], ['name' => 'can-book-ticket', 'allow' => true]]],
            ['name' => 'terminal-reschedule', 'allow' => true, 'buttons' => [
                ['name' => 'view-reschedule-request', 'allow' => true], ['name' => 'approve-reschedule-request', 'allow' => true], ['name' => 'reject-reschedule-request', 'allow' => true]]],
        ]]];
        DB::table('roles')->insert(['id' => 1, 'name' => 'Reviewer', 'company_id' => 1, 'permissions' => json_encode($permissions)]);
        require_once database_path('migrations/2026_12_10_000001_create_terminal_reschedule_requests.php');
        (new \CreateTerminalRescheduleRequests())->up();
        DB::table('terminals')->insert(['id' => 1, 'name' => 'Rawalpindi', 'company_id' => 1, 'reschedule_allowed' => 1, 'is_online_terminal' => 0]);
        User::create(['id' => 1, 'name' => 'Clerk', 'company_id' => 1, 'terminal_id' => 1, 'role_id' => 1]);
        Auth::setUser(User::find(1));
        DB::table('routes')->insert(['id' => 1, 'name' => 'RWP-KHI']);
        DB::table('routes_fares')->insert([['company_id' => 1, 'route_id' => 1, 'departure_city_id' => 10, 'destination_city_id' => 20],
            ['company_id' => 1, 'route_id' => 1, 'departure_city_id' => 20, 'destination_city_id' => 30]]);
        DB::table('cities')->insert([['id' => 10, 'company_id' => 1, 'name' => 'RWP'], ['id' => 20, 'company_id' => 1, 'name' => 'MTN'], ['id' => 30, 'company_id' => 1, 'name' => 'KHI']]);
        DB::table('customers')->insert(['id' => 1, 'name' => 'Passenger']);
        DB::table('bus_classes')->insert(['id' => 1, 'company_id' => 1, 'seat_map' => json_encode([[['seatNo' => '1', 'class' => 1], ['seatNo' => '2', 'class' => 1], ['seatNo' => '3', 'class' => 1]]])]);
        DB::table('schedules')->insert(['id' => 1, 'company_id' => 1, 'route_id' => 1, 'bus_class_id' => 1, 'time' => '21:00:00']);
        DB::table('schedule_details')->insert(['id' => 1, 'company_id' => 1, 'schedule_id' => 1, 'bus_class_id' => 1,
            'departure_id' => 10, 'destination_id' => 30, 'schedule_date' => '2030-01-02', 'departure_date' => '2030-01-02', 'departure_time' => '21:00:00']);
        Ticket::create(['id' => 1, 'company_id' => 1, 'terminal_id' => 1, 'invoice_id' => 20, 'transaction_id' => 'old-reference', 'seat_no' => '1',
            'seat_fare' => 1000, 'discount' => 0, 'bus_class_id' => 1, 'departure_city_id' => 10, 'destination_city_id' => 30,
            'schedule_id' => 1, 'schedule_details_id' => 99, 'schedule_date' => '2030-01-01', 'schedule_time' => '21:00:00',
            'date' => '2030-01-01', 'customer_id' => 1, 'gender' => 1, 'type' => 'booked']);
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    private function payload(array $override = []): array
    {
        return array_merge(['dataAll' => ['id' => 1, 'customer_id' => 999, 'terminal_id' => 999, 'seat_fare' => 1],
            'rescheduleDate' => '2030-01-02', 'rescheduleSchedule' => 1, 'newDepartureTime' => 1, 'dataDepartureCity' => 10,
            'dataDestination' => 30, 'departure_time' => '21:00:00', 'selected_seatNo' => '2', 'selected_seatClass' => 1,
            'selected_seatFare' => 1000, 'overIssueReschedule' => 0, 'refund_amount' => 0, 'reason' => 'Customer requested'], $override);
    }
    private function submit(array $override = [], array $extra = [])
    {
        return app(BookingController::class)->store(Request::create('/', 'POST', array_merge(['rc_flag' => 1, 'data' => [$this->payload($override)]], $extra)));
    }
    private function queue(): TerminalRescheduleRequest
    {
        $res = $this->submit(); $this->assertSame(200, $res->status(), $res->getContent()); $this->assertTrue($res->getData(true)['pending']);
        return TerminalRescheduleRequest::firstOrFail();
    }
    private function approve($id) { return app(TerminalRescheduleController::class)->approve(new Request(['id' => $id])); }
    private function assertApprovalFails($id, string $message)
    {
        try { $this->approve($id); $this->fail('Approval should fail'); }
        catch (ValidationException $e) { $this->assertStringContainsString($message, json_encode($e->errors())); }
        $this->assertSame('pending', TerminalRescheduleRequest::find($id)->status);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_pending_keeps_tickets_and_uses_server_snapshot_and_blocks_duplicates()
    {
        $record = $this->queue();
        $this->assertSame('booked', Ticket::find(1)->type); $this->assertSame('2030-01-01', Ticket::find(1)->date);
        $this->assertEquals(1000, $record->payload['data'][0]['dataAll']['seat_fare']);
        $this->assertEquals(1, $record->payload['data'][0]['dataCustomer']);
        $this->assertSame(422, $this->submit()->status()); $this->assertSame(1, TerminalRescheduleRequest::count());
        $this->assertSame(0, DB::table('ticket_reschedules')->count());
    }
    public function test_approval_moves_once_and_keeps_financial_identity()
    {
        $record = $this->queue();
        $first = $this->approve($record->id); $second = $this->approve($record->id);
        $this->assertSame($first['new_ticket_ids'], $second['new_ticket_ids']);
        $this->assertNull(Ticket::find(1)); $this->assertSame('reschedule', Ticket::withTrashed()->find(1)->type);
        $ticket = Ticket::first(); $this->assertEquals(1, $ticket->customer_id); $this->assertEquals(1, $ticket->terminal_id);
        $this->assertEquals(20, $ticket->invoice_id); $this->assertSame('2', $ticket->seat_no); $this->assertEquals(1000, $ticket->seat_fare - $ticket->discount);
        $this->assertSame('21:00:00', $ticket->schedule_time); $this->assertSame(1, DB::table('ticket_reschedules')->count());
        $this->assertSame('approved', $record->fresh()->status);
    }
    public function test_reject_leaves_original_and_can_be_retried()
    {
        $record = $this->queue();
        app(TerminalRescheduleController::class)->reject(new Request(['id' => $record->id, 'remarks' => 'Customer changed mind']));
        $this->assertSame('rejected', $record->fresh()->status); $this->assertSame('booked', Ticket::find(1)->type);
        $this->assertSame(200, $this->submit()->status());
    }
    public function test_disabled_flow_and_unpaid_reservations_stay_direct()
    {
        config(['services.terminal_reschedules.approval_enabled' => false]);
        DB::table('terminals')->update(['reschedule_allowed' => 0]);
        $res = $this->submit(); $this->assertSame(200, $res->status(), $res->getContent());
        $this->assertArrayNotHasKey('pending', $res->getData(true)); $this->assertSame(0, TerminalRescheduleRequest::count());
        config(['services.terminal_reschedules.approval_enabled' => true]);
        $new = Ticket::first(); $new->update(['type' => 'advance booking']);
        $res = $this->submit(['dataAll' => ['id' => $new->id], 'selected_seatNo' => '3']);
        $this->assertSame(200, $res->status(), $res->getContent()); $this->assertSame(0, TerminalRescheduleRequest::count());
    }
    public function test_terminal_permission_and_json_bypass_are_enforced()
    {
        DB::table('terminals')->update(['reschedule_allowed' => 0]);
        $res = $this->submit([], ['approved_reschedule' => true, 'terminalId' => 999]);
        $this->assertSame(422, $res->status()); $this->assertStringContainsString('not allowed', $res->getContent());
        $this->assertSame('booked', Ticket::find(1)->type);
    }
    public function test_changed_original_blocks_approval()
    {
        $record = $this->queue(); Ticket::find(1)->update(['seat_fare' => 1100]);
        $this->assertApprovalFails($record->id, 'changed after this request');
    }
    public function test_occupied_target_blocks_approval_without_moving_original()
    {
        $record = $this->queue();
        $occupied = Ticket::find(1)->replicate(); $occupied->fill(['seat_no' => '2', 'schedule_date' => '2030-01-02'])->save();
        $this->assertApprovalFails($record->id, 'no longer available'); $this->assertNotNull(Ticket::find(1));
    }
    public function test_dropped_departure_blocks_approval()
    {
        $record = $this->queue(); DB::table('drop_schedules')->insert(['company_id' => 1, 'schedule_id' => 1, 'schedule_date' => '2030-01-02', 'is_drop' => 1]);
        $this->assertApprovalFails($record->id, 'dropped');
    }
    public function test_expired_departure_blocks_approval()
    {
        $record = $this->queue(); Carbon::setTestNow('2030-01-03'); $this->assertApprovalFails($record->id, 'passed');
    }
    public function test_disabled_switch_blocks_pending_approval_but_keeps_history()
    {
        $record = $this->queue(); config(['services.terminal_reschedules.approval_enabled' => false]);
        $this->assertApprovalFails($record->id, 'disabled');
    }
    public function test_qr_and_invalid_refund_are_rejected()
    {
        $this->assertSame(422, $this->submit(['refund_amount' => 500])->status());
        Ticket::find(1)->update(['qr_payment_id' => 1]); $this->assertSame(422, $this->submit()->status());
        $this->assertSame(0, TerminalRescheduleRequest::count());
    }
    public function test_permissions_are_scoped_to_correct_menu_and_company()
    {
        $this->assertTrue(ReschedulePermissions::allows('approve'));
        $role = DB::table('roles')->first(); $p = json_decode($role->permissions, true); $p[0]['childs'][1]['allow'] = false;
        DB::table('roles')->update(['permissions' => json_encode($p)]);
        $this->assertFalse(ReschedulePermissions::allows('approve'));
        DB::table('roles')->update(['company_id' => 2]); $this->assertFalse(ReschedulePermissions::allows('view'));
    }
    public function test_foreign_company_cannot_approve_or_see_request()
    {
        $record = $this->queue(); DB::table('terminal_reschedule_requests')->where('id', $record->id)->update(['company_id' => 2]);
        $list = app(TerminalRescheduleController::class)->index(new Request()); $this->assertSame(0, $list['requests']->total());
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class); $this->approve($record->id);
    }
    public function test_list_contains_requester_dates_and_proposed_route()
    {
        $this->queue(); $list = app(TerminalRescheduleController::class)->index(new Request());
        $row = $list['requests']->items()[0]; $this->assertSame('Clerk', $row['requester']['name']);
        $this->assertSame('Passenger', $row['seats'][0]['passenger']); $this->assertSame('RWP → KHI', $row['seats'][0]['new_route']);
        $this->assertNotEmpty($row['created_at']);
    }

    public function test_quota_is_rechecked_at_approval()
    {
        DB::table('schedule_details')->where('id', 1)->update(['destination_id' => 20]);
        $res = $this->submit(['dataDestination' => 20]); $this->assertSame(200, $res->status(), $res->getContent());
        DB::table('schedules')->update(['intermediate_quota' => 0]);
        $this->assertApprovalFails(TerminalRescheduleRequest::first()->id, 'Quota for midway routes is completed');
    }

    public function test_changed_target_trip_cannot_silently_move_to_another_departure()
    {
        $record = $this->queue(); DB::table('schedule_details')->update(['schedule_date' => '2030-01-03']);
        $this->assertApprovalFails($record->id, 'target trip or bus class changed');
    }

    public function test_cancelled_original_cannot_be_resurrected()
    {
        $record = $this->queue(); Ticket::find(1)->delete();
        $this->assertApprovalFails($record->id, 'selected ticket has changed');
        $this->assertSame(0, Ticket::count());
    }

    public function test_revoked_terminal_and_role_rights_take_effect_immediately()
    {
        $record = $this->queue(); DB::table('terminals')->update(['reschedule_allowed' => 0]);
        $this->assertApprovalFails($record->id, 'no longer allowed');
        DB::table('roles')->update(['permissions' => '[]']);
        try { $this->approve($record->id); $this->fail('Revoked role must not approve'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
    }

    public function test_multiple_tickets_are_atomic_when_one_target_becomes_occupied()
    {
        $second = Ticket::find(1)->replicate(); $second->seat_no = '3'; $second->save();
        $res = app(BookingController::class)->store(Request::create('/', 'POST', ['rc_flag' => 1, 'data' => [
            $this->payload(), $this->payload(['dataAll' => ['id' => $second->id], 'selected_seatNo' => '3'])]]));
        $this->assertSame(200, $res->status(), $res->getContent());
        $occupied = Ticket::find(1)->replicate(); $occupied->fill(['seat_no' => '3', 'schedule_date' => '2030-01-02'])->save();
        $this->assertApprovalFails(TerminalRescheduleRequest::first()->id, 'no longer available');
        $this->assertSame('booked', Ticket::find(1)->type); $this->assertSame('booked', $second->fresh()->type);
        $this->assertSame(0, DB::table('ticket_reschedules')->count());
    }

    public function test_cannot_select_same_seat_twice_or_forged_seat()
    {
        $second = Ticket::find(1)->replicate(); $second->seat_no = '3'; $second->save();
        $res = app(BookingController::class)->store(Request::create('/', 'POST', ['rc_flag' => 1, 'data' => [
            $this->payload(), $this->payload(['dataAll' => ['id' => $second->id]])]]));
        $this->assertSame(422, $res->status());
        $this->assertSame(422, $this->submit(['selected_seatNo' => '900'])->status());
        $this->assertSame(0, TerminalRescheduleRequest::count());
    }

    public function test_all_overlapping_journeys_are_checked_not_just_first_ticket()
    {
        DB::table('schedule_details')->update(['departure_id' => 20]);
        $before = Ticket::find(1)->replicate(); $before->fill(['seat_no' => '2', 'schedule_date' => '2030-01-02', 'destination_city_id' => 20])->save();
        $overlap = Ticket::find(1)->replicate(); $overlap->fill(['seat_no' => '2', 'schedule_date' => '2030-01-02', 'departure_city_id' => 20])->save();
        $res = $this->submit(['dataDepartureCity' => 20]); $this->assertSame(422, $res->status());
        $this->assertStringContainsString('no longer available', $res->getContent());
    }

    public function test_migration_is_repeatable_and_keeps_existing_denials()
    {
        $p = json_decode(DB::table('roles')->value('permissions'), true); $p[0]['childs'][1]['allow'] = false;
        DB::table('roles')->update(['permissions' => json_encode($p)]);
        (new \CreateTerminalRescheduleRequests())->up();
        $saved = json_decode(DB::table('roles')->value('permissions'), true);
        $this->assertFalse($saved[0]['childs'][1]['allow']);
        $this->assertCount(2, $saved[0]['childs']);
    }

    public function test_late_database_failure_rolls_back_whole_approval_batch()
    {
        $second = Ticket::find(1)->replicate(); $second->seat_no = '3'; $second->save();
        $res = app(BookingController::class)->store(Request::create('/', 'POST', ['rc_flag' => 1, 'data' => [
            $this->payload(), $this->payload(['dataAll' => ['id' => $second->id], 'selected_seatNo' => '3'])]]));
        $this->assertSame(200, $res->status(), $res->getContent());
        // Deliberate SQLite-only failure after the first ticket has been moved.
        DB::unprepared("CREATE TRIGGER fail_second_reschedule BEFORE INSERT ON ticket_reschedules WHEN CAST(NEW.old_ticket_id AS INTEGER) = 2 BEGIN SELECT RAISE(ABORT, 'Test rollback'); END");
        $this->assertApprovalFails(TerminalRescheduleRequest::first()->id, 'database transaction');
        $this->assertSame(2, Ticket::count()); $this->assertSame('booked', Ticket::find(1)->type);
        $this->assertSame(0, DB::table('ticket_reschedules')->count());
    }
}
