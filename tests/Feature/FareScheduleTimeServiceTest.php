<?php

namespace Tests\Feature;

use App\Http\Controllers\FareTableController;
use App\Models\User;
use App\Services\FareScheduleTimeService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\Request;
use Tests\TestCase;

class FareScheduleTimeServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Carbon::setTestNow(Carbon::parse('2026-11-22 09:00:00'));

        Schema::create('routes_fares', function (Blueprint $t) {
            $t->id(); $t->integer('company_id'); $t->integer('route_id'); $t->integer('fare_id');
            $t->integer('fare_class_id'); $t->integer('departure_city_id'); $t->integer('destination_city_id');
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('schedules', function (Blueprint $t) {
            $t->id(); $t->integer('company_id'); $t->integer('route_id'); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('schedule_details', function (Blueprint $t) {
            $t->id(); $t->integer('company_id'); $t->integer('schedule_id');
            $t->integer('departure_id'); $t->integer('destination_id');
            $t->date('schedule_date'); $t->date('departure_date'); $t->time('departure_time');
            $t->softDeletes(); $t->timestamps();
        });
        Schema::create('tickets', function (Blueprint $t) {
            $t->id(); $t->integer('company_id'); $t->integer('schedule_details_id');
            $t->date('date'); $t->time('schedule_time'); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('fare_tables', function (Blueprint $t) {
            $t->id(); $t->integer('company_id'); $t->integer('from_city_id'); $t->integer('to_city_id');
            $t->integer('fare_class'); $t->decimal('fare'); $t->string('time_difference');
            $t->integer('distance_in_km')->nullable(); $t->integer('hide')->default(0);
            $t->integer('updated_by')->nullable(); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->text('permissions'); $t->softDeletes(); $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->id(); $t->integer('company_id'); $t->integer('role_id'); $t->string('name'); $t->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $t) {
            $t->id(); $t->integer('company_id'); $t->integer('activity_by');
            $t->text('message'); $t->string('requested_host')->nullable(); $t->softDeletes(); $t->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_changed_adjacent_travel_time_updates_future_downstream_departures_and_tickets_only(): void
    {
        DB::table('schedules')->insert(['id' => 10, 'company_id' => 1, 'route_id' => 5]);
        DB::table('routes_fares')->insert([
            ['id' => 1, 'company_id' => 1, 'route_id' => 5, 'fare_id' => 101, 'fare_class_id' => 1, 'departure_city_id' => 1, 'destination_city_id' => 2],
            ['id' => 2, 'company_id' => 1, 'route_id' => 5, 'fare_id' => 102, 'fare_class_id' => 1, 'departure_city_id' => 1, 'destination_city_id' => 3],
            ['id' => 3, 'company_id' => 1, 'route_id' => 5, 'fare_id' => 103, 'fare_class_id' => 1, 'departure_city_id' => 2, 'destination_city_id' => 3],
            ['id' => 4, 'company_id' => 1, 'route_id' => 5, 'fare_id' => 201, 'fare_class_id' => 2, 'departure_city_id' => 1, 'destination_city_id' => 2],
        ]);
        DB::table('schedule_details')->insert([
            ['id' => 11, 'company_id' => 1, 'schedule_id' => 10, 'departure_id' => 1, 'destination_id' => 2, 'schedule_date' => '2026-11-22', 'departure_date' => '2026-11-22', 'departure_time' => '23:00:00'],
            ['id' => 12, 'company_id' => 1, 'schedule_id' => 10, 'departure_id' => 2, 'destination_id' => 3, 'schedule_date' => '2026-11-22', 'departure_date' => '2026-11-23', 'departure_time' => '02:00:00'],
            ['id' => 13, 'company_id' => 1, 'schedule_id' => 10, 'departure_id' => 1, 'destination_id' => 2, 'schedule_date' => '2026-11-21', 'departure_date' => '2026-11-21', 'departure_time' => '23:00:00'],
            ['id' => 14, 'company_id' => 1, 'schedule_id' => 10, 'departure_id' => 2, 'destination_id' => 3, 'schedule_date' => '2026-11-21', 'departure_date' => '2026-11-22', 'departure_time' => '02:00:00'],
        ]);
        DB::table('tickets')->insert([
            ['id' => 21, 'company_id' => 1, 'schedule_details_id' => 11, 'date' => '2026-11-22', 'schedule_time' => '23:00:00'],
            ['id' => 22, 'company_id' => 1, 'schedule_details_id' => 12, 'date' => '2026-11-23', 'schedule_time' => '02:00:00'],
            ['id' => 23, 'company_id' => 1, 'schedule_details_id' => 14, 'date' => '2026-11-22', 'schedule_time' => '02:00:00'],
        ]);

        $updated = app(FareScheduleTimeService::class)->applyChanges(1, [
            101 => ['03:00', '04:30'],
            103 => ['02:00', '02:30'],
            201 => ['03:00', '05:00'], // Another fare class must not shift the same service twice.
        ]);

        $this->assertSame(1, $updated);
        $this->assertSame('23:00:00', DB::table('schedule_details')->where('id', 11)->value('departure_time'));
        $this->assertSame('03:30:00', DB::table('schedule_details')->where('id', 12)->value('departure_time'));
        $this->assertSame('03:30:00', DB::table('tickets')->where('id', 22)->value('schedule_time'));
        $this->assertSame('02:00:00', DB::table('tickets')->where('id', 23)->value('schedule_time'));
        $this->assertSame('23:00:00', DB::table('tickets')->where('id', 21)->value('schedule_time'));
    }

    public function test_save_updates_exact_fare_row_and_reverse_and_does_not_claim_missing_row_succeeded(): void
    {
        DB::table('roles')->insert(['id' => 1, 'name' => 'Fare editor', 'permissions' => json_encode([
            ['name' => 'buses', 'allow' => true, 'childs' => [['name' => 'fare-table', 'allow' => true]]],
        ])]);
        DB::table('users')->insert(['id' => 1, 'company_id' => 1, 'role_id' => 1, 'name' => 'Editor']);
        Auth::setUser(User::find(1));
        DB::table('fare_tables')->insert([
            ['id' => 101, 'company_id' => 1, 'from_city_id' => 1, 'to_city_id' => 2, 'fare_class' => 1, 'fare' => 2000, 'time_difference' => '03:00', 'distance_in_km' => 300],
            ['id' => 102, 'company_id' => 1, 'from_city_id' => 2, 'to_city_id' => 1, 'fare_class' => 1, 'fare' => 2000, 'time_difference' => '03:00', 'distance_in_km' => 300],
            ['id' => 103, 'company_id' => 2, 'from_city_id' => 1, 'to_city_id' => 2, 'fare_class' => 1, 'fare' => 2000, 'time_difference' => '03:00', 'distance_in_km' => 300],
            ['id' => 104, 'company_id' => 1, 'from_city_id' => 1, 'to_city_id' => 2, 'fare_class' => 2, 'fare' => 3000, 'time_difference' => '03:00', 'distance_in_km' => 300],
        ]);
        $payload = ['mydata' => [[
            'id' => 101, 'fare' => 2500, 'time_difference' => '04:30',
            'distance_in_km' => 320, 'hide' => 0, 'reverse' => 1,
        ]]];

        $response = app(FareTableController::class)->fareUpdateMultiple(Request::create('/fare-table/fare/update/multiple', 'POST', $payload));
        $this->assertSame(200, $response->status());
        $this->assertSame('04:30', DB::table('fare_tables')->where('id', 101)->value('time_difference'));
        $this->assertSame('04:30', DB::table('fare_tables')->where('id', 102)->value('time_difference'));
        $this->assertSame('04:30', DB::table('fare_tables')->where('id', 104)->value('time_difference'));
        $this->assertSame('3000', (string) (int) DB::table('fare_tables')->where('id', 104)->value('fare'));
        $this->assertSame('03:00', DB::table('fare_tables')->where('id', 103)->value('time_difference'));
        $this->assertSame('2500', (string) (int) DB::table('fare_tables')->where('id', 101)->value('fare'));

        $payload['mydata'][0]['id'] = 999;
        $response = app(FareTableController::class)->fareUpdateMultiple(Request::create('/fare-table/fare/update/multiple', 'POST', $payload));
        $this->assertSame(422, $response->status());
    }

    public function test_departure_and_ticket_date_roll_over_midnight(): void
    {
        DB::table('schedules')->insert(['id' => 10, 'company_id' => 1, 'route_id' => 5]);
        DB::table('routes_fares')->insert([
            ['id' => 1, 'company_id' => 1, 'route_id' => 5, 'fare_id' => 101, 'fare_class_id' => 1, 'departure_city_id' => 1, 'destination_city_id' => 2],
            ['id' => 2, 'company_id' => 1, 'route_id' => 5, 'fare_id' => 102, 'fare_class_id' => 1, 'departure_city_id' => 1, 'destination_city_id' => 3],
            ['id' => 3, 'company_id' => 1, 'route_id' => 5, 'fare_id' => 103, 'fare_class_id' => 1, 'departure_city_id' => 2, 'destination_city_id' => 3],
        ]);
        DB::table('schedule_details')->insert([
            'id' => 12, 'company_id' => 1, 'schedule_id' => 10, 'departure_id' => 2,
            'destination_id' => 3, 'schedule_date' => '2026-11-22',
            'departure_date' => '2026-11-22', 'departure_time' => '23:30:00',
        ]);
        DB::table('tickets')->insert([
            'id' => 22, 'company_id' => 1, 'schedule_details_id' => 12,
            'date' => '2026-11-22', 'schedule_time' => '23:30:00',
        ]);

        $this->assertSame(1, app(FareScheduleTimeService::class)->applyChanges(1, [101 => ['03:00', '04:00']]));
        $this->assertSame('2026-11-23', DB::table('schedule_details')->where('id', 12)->value('departure_date'));
        $this->assertSame('00:30:00', DB::table('schedule_details')->where('id', 12)->value('departure_time'));
        $this->assertSame('2026-11-23', DB::table('tickets')->where('id', 22)->value('date'));
        $this->assertSame('00:30:00', DB::table('tickets')->where('id', 22)->value('schedule_time'));
    }
}
