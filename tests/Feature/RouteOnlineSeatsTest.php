<?php

namespace Tests\Feature;

use App\Http\Controllers\RouteController;
use App\Models\User;
use App\Support\RouteOnlineSeats;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RouteOnlineSeatsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::clearResolvedInstance('db.schema');
        foreach ([
            'routes' => ['company_id', 'hide', 'name', 'via', 'online_seats', 'commission_route', 'online_seat_choices'],
            'routes_fares' => ['company_id', 'route_id', 'departure_city_id', 'destination_city_id'],
            'route_online_terminals' => ['company_id', 'route_id', 'terminal_id'],
            'terminals' => ['company_id', 'hide', 'is_online_terminal', 'name'],
            'roles' => ['name', 'permissions'],
            'activity_logs' => ['company_id', 'activity_by', 'message', 'requested_host'],
            'tickets' => ['schedule_id', 'schedule_date', 'schedule_time', 'seat_no'],
            'schedule_details' => ['schedule_id', 'departure_date', 'departure_time'],
        ] as $name => $columns) {
            Schema::create($name, function (Blueprint $t) use ($columns) {
                $t->id(); foreach ($columns as $column) $t->text($column)->nullable();
                $t->timestamps(); $t->softDeletes();
            });
        }
        DB::table('routes')->insert(['id' => 1, 'company_id' => 1, 'hide' => 0, 'online_seat_choices' => '1,2,3', 'online_seats' => 10]);
        DB::table('routes_fares')->insert(['id' => 1, 'company_id' => 1, 'route_id' => 1, 'departure_city_id' => 1, 'destination_city_id' => 2]);
        foreach ([1, 2, 3] as $id) {
            DB::table('terminals')->insert(['id' => $id, 'company_id' => $id === 3 ? 2 : 1, 'hide' => 0, 'is_online_terminal' => 1]);
        }
        DB::table('route_online_terminals')->insert(['company_id' => 1, 'route_id' => 1, 'terminal_id' => 1]);
        DB::table('roles')->insert(['id' => 1, 'name' => 'Route editor', 'permissions' => json_encode([
            ['name' => 'buses', 'childs' => [['name' => 'routes', 'buttons' => [['name' => 'edit-routes', 'allow' => true]]]]],
        ])]);
        Auth::setUser((new User)->forceFill(['id' => 1, 'name' => 'Editor', 'company_id' => 1, 'terminal_id' => 1, 'role_id' => 1]));
        require_once database_path('migrations/2026_12_03_000001_add_allowed_seats_to_route_online_terminals.php');
    }

    protected function tearDown(): void { DB::purge('sqlite'); parent::tearDown(); }

    private function migrate(): void { (new \AddAllowedSeatsToRouteOnlineTerminals)->up(); }

    private function payload(): array
    {
        return ['id' => 1, 'routeStartName' => 'Origin', 'routeEndName' => 'Destination', 'routeVia' => '',
            'routeSeat' => 10, 'commissionRoute' => 0, 'online_seat_choices' => '1,2,3', 'cityIds' => [1, 2],
            'terminals' => [1, 2], 'terminal_seat_choices' => [
                ['terminal_id' => 1, 'allowed_seats' => '01, 2,2'], ['terminal_id' => 2, 'allowed_seats' => '5,6'],
            ]];
    }

    public function test_migration_and_legacy_fallback_preserve_current_settings(): void
    {
        $route = (object) ['id' => 1, 'online_seat_choices' => '1,2,3'];
        $this->assertSame(['1', '2', '3'], RouteOnlineSeats::choices($route, Auth::user()));
        $this->migrate();
        $this->assertNull(DB::table('route_online_terminals')->value('allowed_seats'));
        $this->assertSame(['1', '2', '3'], RouteOnlineSeats::choices($route, Auth::user()));
    }

    public function test_save_and_edit_roundtrip_keep_terminal_lists_separate_and_do_not_change_existing_trips(): void
    {
        $this->migrate();
        DB::table('tickets')->insert(['schedule_id' => 1, 'schedule_date' => '2026-12-04', 'schedule_time' => '21:00', 'seat_no' => '1']);
        DB::table('schedule_details')->insert(['schedule_id' => 1, 'departure_date' => '2026-12-04', 'departure_time' => '21:00']);
        $before = [];
        foreach (['tickets', 'schedule_details', 'routes_fares'] as $table) $before[$table] = DB::table($table)->get()->toJson();
        $controller = new RouteController;
        $this->assertSame(['message' => 'success'], $controller->update(new Request($this->payload())));
        $route = (object) ['id' => 1, 'online_seat_choices' => '1,2,3'];
        $this->assertSame(['1', '2'], RouteOnlineSeats::choices($route, Auth::user()));
        $other = (object) ['company_id' => 1, 'terminal_id' => 2];
        $this->assertSame(['5', '6'], RouteOnlineSeats::choices($route, $other));
        $edit = $controller->edit(new Request(['id' => 1]));
        $this->assertSame(['1,2', '5,6'], $edit['terminalSeatChoices']->pluck('allowed_seats')->all());
        $legacy = $this->payload(); unset($legacy['terminal_seat_choices']);
        $this->assertSame(['message' => 'success'], $controller->update(new Request($legacy)));
        $this->assertSame(['5', '6'], RouteOnlineSeats::choices($route, $other));
        foreach ($before as $table => $data) $this->assertSame($data, DB::table($table)->get()->toJson(), $table . ' unchanged');
    }

    public function test_blank_override_is_unrestricted_and_company_isolation_is_preserved(): void
    {
        $this->migrate();
        DB::table('route_online_terminals')->update(['allowed_seats' => '']);
        DB::table('route_online_terminals')->insert(['company_id' => 2, 'route_id' => 1, 'terminal_id' => 1, 'allowed_seats' => '8']);
        $route = (object) ['id' => 1, 'online_seat_choices' => '1,2,3'];
        $this->assertNull(RouteOnlineSeats::choices($route, Auth::user()));
        $this->assertSame(['8'], RouteOnlineSeats::choices($route, (object) ['company_id' => 2, 'terminal_id' => 1]));
    }

    public function test_invalid_or_unselected_or_foreign_terminal_settings_are_rejected_before_writes(): void
    {
        $this->migrate();
        foreach (['1-3', '0', '10000', 'abc'] as $invalid) {
            $payload = $this->payload(); $payload['terminal_seat_choices'][0]['allowed_seats'] = $invalid;
            $this->assertSame(422, (new RouteController)->update(new Request($payload))->getStatusCode());
        }
        foreach ([[1], [1, 3]] as $terminals) {
            $payload = $this->payload(); $payload['terminals'] = $terminals;
            $this->assertSame(422, (new RouteController)->update(new Request($payload))->getStatusCode());
        }
        $this->assertSame(1, DB::table('route_online_terminals')->count());
        $this->assertNull(DB::table('route_online_terminals')->value('allowed_seats'));
    }

    public function test_new_settings_require_migration_instead_of_silently_losing_data(): void
    {
        $response = (new RouteController)->update(new Request($this->payload()));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('migration', $response->getContent());
    }

    public function test_both_partner_controllers_apply_the_terminal_resolver_to_preview_and_store(): void
    {
        foreach (['BookingApiController', 'TicketingApiController'] as $controller) {
            $source = file_get_contents(app_path('Http/Controllers/Api/' . $controller . '.php'));
            $this->assertSame(2, substr_count($source, 'RouteOnlineSeats::choices($schedule->route, Auth::user())'));
            $this->assertStringNotContainsString('explode(",", $schedule->route->online_seat_choices)', $source);
        }
    }
}
