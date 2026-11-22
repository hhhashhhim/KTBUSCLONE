<?php

namespace Tests\Feature;

use App\Http\Controllers\Report\AdvanceSalesReportController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdvanceSalesReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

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
            $table->boolean('is_super_admin')->default(false);
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->integer('company_id');
            $table->integer('schedule_id')->nullable();
            $table->integer('schedule_details_id')->nullable();
            $table->integer('terminal_id')->nullable();
            $table->integer('route_id')->nullable();
            $table->integer('bus_class_id')->nullable();
            $table->integer('bus_id')->nullable();
            $table->integer('customer_id')->nullable();
            $table->integer('updated_by')->nullable();
            $table->string('type');
            $table->string('seat_no');
            $table->decimal('seat_fare')->default(0);
            $table->decimal('discount')->default(0);
            $table->string('invoice_id')->nullable();
            $table->string('transaction_id')->nullable();
            $table->date('date');
            $table->date('schedule_date');
            $table->time('schedule_time')->nullable();
            $table->time('schedule_time_exact')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('ticket_e_l_t_s', function (Blueprint $table) {
            $table->id();
            $table->integer('ticket_id');
            $table->decimal('elt_price')->default(0);
            $table->softDeletes();
        });
        foreach (['terminals', 'bus_classes', 'routes', 'schedules', 'buses', 'customers'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                $table->string('name')->nullable();
                if ($name === 'routes') $table->string('via')->nullable();
                if ($name === 'schedules') $table->time('time')->nullable();
                if ($name === 'buses') $table->string('bus_number')->nullable();
                if ($name === 'customers') {
                    $table->string('contact')->nullable();
                    $table->string('cnic')->nullable();
                }
                $table->softDeletes();
            });
        }

        DB::table('roles')->insert(['id' => 1, 'name' => 'Report viewer', 'permissions' => json_encode([
            ['name' => 'reports', 'allow' => true, 'childs' => [['name' => 'sales', 'allow' => true]]],
        ])]);
        DB::table('users')->insert(['id' => 1, 'company_id' => 1, 'role_id' => 1, 'is_super_admin' => 1, 'name' => 'Viewer']);
        Auth::setUser(User::find(1));
    }

    public function test_report_includes_booked_tickets_on_the_trip_even_with_an_old_detail_and_missing_exact_time(): void
    {
        DB::table('tickets')->insert([
            ['id' => 21, 'company_id' => 1, 'schedule_id' => 1466, 'schedule_details_id' => 2506508, 'type' => 'booked', 'seat_no' => '1', 'date' => '2026-11-22', 'schedule_date' => '2026-11-22', 'schedule_time' => '21:00:00', 'schedule_time_exact' => '21:00:00'],
            ['id' => 22, 'company_id' => 1, 'schedule_id' => 1466, 'schedule_details_id' => 2496108, 'type' => 'booked', 'seat_no' => '2', 'date' => '2026-11-22', 'schedule_date' => '2026-11-22', 'schedule_time' => '21:00:00', 'schedule_time_exact' => null],
            ['id' => 23, 'company_id' => 1, 'schedule_id' => 1466, 'schedule_details_id' => 2506508, 'type' => 'canceled', 'seat_no' => '3', 'date' => '2026-11-22', 'schedule_date' => '2026-11-22', 'schedule_time' => '21:00:00', 'schedule_time_exact' => '21:00:00'],
            ['id' => 24, 'company_id' => 1, 'schedule_id' => 1466, 'schedule_details_id' => 2506508, 'type' => 'booked', 'seat_no' => '4', 'date' => '2026-11-22', 'schedule_date' => '2026-11-22', 'schedule_time' => '17:00:00', 'schedule_time_exact' => '17:00:00'],
        ]);

        $filters = [
            'fromDateTime' => '2026-11-22 18:55:00',
            'toDateTime' => '2026-11-23 00:00:00',
            'counterSale' => false,
        ];
        $ticketQueries = [];
        DB::listen(function ($query) use (&$ticketQueries) {
            if (strpos($query->sql, 'from "tickets"') !== false) {
                $ticketQueries[] = $query->sql;
            }
        });
        $controller = app(AdvanceSalesReportController::class);
        $result = $controller->filterData(Request::create('/advance/sales/fetchFilterData', 'POST', $filters));
        $pdf = $controller->advanceSalePdf(Request::create('/advance/sales/pdf', 'POST', $filters));

        $this->assertEqualsCanonicalizing(['1', '2'], array_column($result['record'], 'seat_no'));
        $this->assertSame(['09:00 PM', '09:00 PM'], array_column($result['record'], 'time'));
        $this->assertEqualsCanonicalizing(['1', '2'], array_column($pdf->getData()['record'], 'seat_no'));
        $this->assertCount(2, $ticketQueries);
        foreach ($ticketQueries as $sql) {
            $this->assertStringContainsString('"schedule_date" between ? and ?', $sql);
        }
    }

    public function test_report_failure_returns_a_searchable_error_reference(): void
    {
        Schema::drop('tickets');

        $response = app(AdvanceSalesReportController::class)->filterData(Request::create(
            '/advance/sales/fetchFilterData',
            'POST',
            ['fromDateTime' => '2026-11-22 00:00:00', 'toDateTime' => '2026-11-23 00:00:00']
        ));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertNotEmpty($response->getData(true)['reference']);
        $this->assertStringContainsString('Advance sales report could not be loaded', $response->getData(true)['message']);
    }
}
