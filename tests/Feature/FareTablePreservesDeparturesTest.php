<?php

namespace Tests\Feature;

use App\Http\Controllers\FareTableController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FareTablePreservesDeparturesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('fare_tables', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id');
            $table->integer('from_city_id');
            $table->integer('to_city_id');
            $table->integer('fare_class');
            $table->decimal('fare');
            $table->string('time_difference');
            $table->integer('distance_in_km')->nullable();
            $table->integer('hide')->default(0);
            $table->integer('updated_by')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('schedule_details', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id');
            $table->integer('schedule_id');
            $table->date('schedule_date');
            $table->date('departure_date');
            $table->time('departure_time');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id');
            $table->integer('schedule_id');
            $table->integer('schedule_details_id');
            $table->date('date');
            $table->date('schedule_date');
            $table->time('schedule_time');
            $table->time('schedule_time_exact')->nullable();
            $table->string('seat_no');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('permissions');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id');
            $table->integer('role_id');
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id');
            $table->integer('activity_by');
            $table->text('message');
            $table->string('requested_host')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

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
        DB::table('schedule_details')->insert([
            ['id' => 11, 'company_id' => 1, 'schedule_id' => 10, 'schedule_date' => '2026-11-22', 'departure_date' => '2026-11-22', 'departure_time' => '21:00:00'],
            ['id' => 12, 'company_id' => 1, 'schedule_id' => 10, 'schedule_date' => '2026-11-22', 'departure_date' => '2026-11-23', 'departure_time' => '02:00:00'],
        ]);
        DB::table('tickets')->insert([
            ['id' => 21, 'company_id' => 1, 'schedule_id' => 10, 'schedule_details_id' => 11, 'date' => '2026-11-22', 'schedule_date' => '2026-11-22', 'schedule_time' => '21:00:00', 'schedule_time_exact' => '21:00:00', 'seat_no' => '1'],
            ['id' => 22, 'company_id' => 1, 'schedule_id' => 10, 'schedule_details_id' => 12, 'date' => '2026-11-23', 'schedule_date' => '2026-11-22', 'schedule_time' => '02:00:00', 'schedule_time_exact' => '21:00:00', 'seat_no' => '2'],
        ]);
    }

    public function test_saving_fares_and_travel_times_does_not_move_existing_departures_or_tickets(): void
    {
        $departures = DB::table('schedule_details')->orderBy('id')->get()->toArray();
        $tickets = DB::table('tickets')->orderBy('id')->get()->toArray();

        $response = app(FareTableController::class)->fareUpdateMultiple(Request::create('/fare-table/fare/update/multiple', 'POST', [
            'mydata' => [[
                'id' => 101, 'fare' => 2500, 'time_difference' => '04:30',
                'distance_in_km' => 320, 'hide' => 0, 'reverse' => 1,
            ]],
        ]));

        $this->assertSame(200, $response->status());
        $this->assertSame(0, $response->getData(true)['updated_departures']);
        $this->assertSame('04:30', DB::table('fare_tables')->where('id', 101)->value('time_difference'));
        $this->assertSame('04:30', DB::table('fare_tables')->where('id', 102)->value('time_difference'));
        $this->assertSame('04:30', DB::table('fare_tables')->where('id', 104)->value('time_difference'));
        $this->assertSame(2500, (int) DB::table('fare_tables')->where('id', 101)->value('fare'));
        $this->assertSame(3000, (int) DB::table('fare_tables')->where('id', 104)->value('fare'));
        $this->assertSame('03:00', DB::table('fare_tables')->where('id', 103)->value('time_difference'));
        $this->assertEquals($departures, DB::table('schedule_details')->orderBy('id')->get()->toArray());
        $this->assertEquals($tickets, DB::table('tickets')->orderBy('id')->get()->toArray());
    }

    public function test_single_fare_price_update_also_preserves_departures_and_tickets(): void
    {
        $departures = DB::table('schedule_details')->orderBy('id')->get()->toArray();
        $tickets = DB::table('tickets')->orderBy('id')->get()->toArray();

        $response = app(FareTableController::class)->fareUpdate(Request::create('/fare-table/fare/update', 'POST', [
            'fromCity' => 1, 'toCity' => 2, 'fareClass' => 1, 'updatedFare' => 2600, 'reverse' => true,
        ]));

        $this->assertSame(200, $response->status());
        $this->assertSame(2600, (int) DB::table('fare_tables')->where('id', 101)->value('fare'));
        $this->assertSame(2600, (int) DB::table('fare_tables')->where('id', 102)->value('fare'));
        $this->assertEquals($departures, DB::table('schedule_details')->orderBy('id')->get()->toArray());
        $this->assertEquals($tickets, DB::table('tickets')->orderBy('id')->get()->toArray());
    }
}
