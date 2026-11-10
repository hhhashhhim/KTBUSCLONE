<?php

namespace Tests\Feature;

use App\Http\Controllers\Report\BookingDiscountReportsController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BookingDiscountReportsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'booking_discount_test', 'database.connections.booking_discount_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::setDefaultConnection('booking_discount_test');
        Schema::clearResolvedInstance('db.schema');

        foreach (['users' => ['company_id', 'name', 'role_id'], 'roles' => ['permissions'],
            'customers' => ['name', 'cnic'], 'routes' => ['company_id', 'name'],
            'terminals' => ['company_id', 'name'], 'bus_classes' => ['company_id', 'name']] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->increments('id');
                foreach ($columns as $column) $table->text($column)->nullable();
                $table->timestamps(); $table->softDeletes();
            });
        }
        Schema::create('tickets', function (Blueprint $table) {
            $table->increments('id');
            foreach (['company_id', 'customer_id', 'route_id', 'terminal_id', 'bus_class_id', 'added_by', 'invoice_id',
                'seat_no', 'type', 'discount_type'] as $column) $table->text($column)->nullable();
            foreach (['seat_fare', 'discount', 'quota_discount', 'terminal_discount',
                'schedule_discount', 'points_usage'] as $column) $table->decimal($column, 12, 2)->nullable();
            $table->timestamps(); $table->softDeletes();
        });

        DB::table('roles')->insert(['id' => 1, 'permissions' => json_encode([['name' => 'reports', 'allow' => true, 'childs' => [['name' => 'booking-discount-reports', 'allow' => true]]]])]);
        DB::table('users')->insert(['id' => 1, 'company_id' => 1, 'role_id' => 1, 'name' => 'Staff']);
        Auth::setUser(User::find(1));
        DB::table('customers')->insert(['id' => 1, 'name' => 'A customer', 'cnic' => '123']);
        DB::table('routes')->insert(['id' => 1, 'company_id' => 1, 'name' => 'Rawalpindi-Karachi']);
        DB::table('terminals')->insert(['id' => 1, 'company_id' => 1, 'name' => 'Rawalpindi']);
        DB::table('bus_classes')->insert(['id' => 1, 'company_id' => 1, 'name' => 'Executive']);

        $this->ticket(1, ['discount_type' => 'card', 'seat_fare' => 900, 'discount' => 100,
            'quota_discount' => 20, 'terminal_discount' => 30, 'schedule_discount' => 50, 'points_usage' => 2]);
        $this->ticket(2, ['discount_type' => 'discount', 'seat_fare' => 500, 'discount' => 40]);
        $this->ticket(3, ['discount_type' => 'card', 'seat_fare' => 700, 'discount' => 100, 'deleted_at' => '2026-11-10 12:00:00']);
        $this->ticket(4, ['company_id' => 2, 'discount_type' => 'card', 'seat_fare' => 900, 'discount' => 200]);
        $this->ticket(5, ['type' => 'advance booking', 'discount_type' => 'card', 'seat_fare' => 900, 'discount' => 200]);
    }

    private function ticket(int $id, array $overrides): void
    {
        DB::table('tickets')->insert(array_merge([
            'id' => $id, 'company_id' => 1, 'customer_id' => 1, 'route_id' => 1, 'terminal_id' => 1,
            'bus_class_id' => 1, 'added_by' => 1, 'invoice_id' => 100 + $id, 'seat_no' => $id,
            'type' => 'booked', 'discount' => 0, 'quota_discount' => 0, 'terminal_discount' => 0,
            'schedule_discount' => 0, 'points_usage' => 0, 'created_at' => '2026-11-10 09:00:00',
        ], $overrides));
    }

    private function report(string $type): array
    {
        return app(BookingDiscountReportsController::class)->run(new Request([
            'report' => $type, 'from' => '2026-11-01', 'to' => '2026-11-30',
        ]))->getData(true);
    }

    public function test_reports_exclude_cancelled_reserved_and_other_company_tickets_without_double_counting_quota(): void
    {
        $route = $this->report('routes');
        $this->assertCount(1, $route['rows']);
        $this->assertSame('Rawalpindi-Karachi', $route['rows'][0]['group_label']);
        $this->assertEquals(2, $route['summary']['seats']);
        $this->assertEquals(1480, $route['summary']['gross_fare']);
        $this->assertEquals(140, $route['summary']['ticket_discount']);
        $this->assertEquals(20, $route['summary']['quota_discount']);
        $this->assertEquals(1260, $route['summary']['net_sales']);
        $this->assertEquals(
            $route['summary']['gross_fare'] - $route['summary']['net_sales'],
            $route['summary']['ticket_discount'] + $route['summary']['terminal_discount'] + $route['summary']['schedule_discount']
        );

        $loyalty = $this->report('loyalty-customers');
        $this->assertEquals(1, $loyalty['summary']['seats']);
        $this->assertEquals(2, $loyalty['summary']['loyalty_points']);
        $this->assertEquals(100, $loyalty['summary']['ticket_discount']);
        $this->assertSame('2026-11', $loyalty['rows'][0]['period']);

        $tickets = $this->report('tickets');
        $this->assertCount(2, $tickets['rows']);
    }

    public function test_permission_is_required(): void
    {
        DB::table('roles')->where('id', 1)->update(['permissions' => json_encode([['name' => 'reports', 'allow' => true, 'childs' => [
            ['name' => 'close-trip', 'allow' => true], ['name' => 'booking-discount-reports', 'allow' => false],
        ]]])]);
        $this->assertSame(403, app(BookingDiscountReportsController::class)->run(new Request([
            'report' => 'routes', 'from' => '2026-11-01', 'to' => '2026-11-30',
        ]))->status());
    }

    public function test_existing_closed_trip_roles_can_open_report_before_permission_migration(): void
    {
        DB::table('roles')->where('id', 1)->update(['permissions' => json_encode([['name' => 'reports', 'allow' => true, 'childs' => [
            ['name' => 'close-trip', 'allow' => true],
        ]]])]);
        $this->assertEquals(2, $this->report('routes')['summary']['seats']);
    }

    public function test_every_report_view_runs_and_options_remain_company_scoped(): void
    {
        foreach (['loyalty-customers', 'customer-discounts', 'routes', 'terminals', 'staff',
            'bus-classes', 'daily', 'monthly', 'methods', 'tickets'] as $type) {
            $result = $this->report($type);
            $this->assertNotEmpty($result['rows'], $type);
            $this->assertEquals($type === 'loyalty-customers' ? 1 : 2, $result['summary']['seats'], $type);
        }

        DB::table('routes')->insert(['id' => 2, 'company_id' => 2, 'name' => 'Other company']);
        $options = app(BookingDiscountReportsController::class)->options()->getData(true);
        $this->assertCount(1, $options['routes']);
    }

    public function test_permission_migration_places_report_after_closed_trip_and_preserves_existing_roles(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->increments('id'); $table->text('modules')->nullable();
        });
        $modules = [['name' => 'reports', 'allow' => true, 'childs' => [
            ['name' => 'close-trip', 'allow' => true], ['name' => 'expenses', 'allow' => true],
        ]]];
        DB::table('companies')->insert(['id' => 1, 'modules' => json_encode($modules)]);
        DB::table('roles')->where('id', 1)->update(['permissions' => json_encode($modules)]);

        require_once database_path('migrations/2026_11_10_000001_add_booking_discount_report_permission.php');
        $migration = new \AddBookingDiscountReportPermission;
        $migration->up();

        foreach ([['companies', 'modules'], ['roles', 'permissions']] as [$table, $column]) {
            $children = json_decode(DB::table($table)->where('id', 1)->value($column), true)[0]['childs'];
            $this->assertSame(['close-trip', 'booking-discount-reports', 'expenses'], array_column($children, 'name'));
            $this->assertTrue($children[1]['allow']);
        }

        $migration->down();
        $children = json_decode(DB::table('roles')->where('id', 1)->value('permissions'), true)[0]['childs'];
        $this->assertSame(['close-trip', 'expenses'], array_column($children, 'name'));
    }
}
