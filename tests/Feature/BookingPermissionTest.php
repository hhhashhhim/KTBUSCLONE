<?php

namespace Tests\Feature;

use App\Http\Controllers\Booking\BookingController;
use App\Http\Controllers\RoleController;
use App\Models\admin\Role;
use App\Models\Company;
use App\Models\User;
use App\Support\BookingPermissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BookingPermissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        foreach (['roles' => ['name', 'company_id', 'permissions'], 'companies' => ['name', 'modules'],
            'activity_logs' => ['activity_by', 'message', 'requested_host', 'company_id']] as $name => $columns) {
            Schema::create($name, function (Blueprint $t) use ($columns) {
                $t->id(); foreach ($columns as $column) $t->text($column)->nullable();
                $t->timestamps(); $t->softDeletes();
            });
        }
        Company::create(['id' => 1, 'name' => 'Test company', 'modules' => $this->permissions()]);
        $this->legacyRole();
        Auth::setUser((new User)->forceFill(['id' => 1, 'name' => 'Agent', 'role_id' => 1, 'company_id' => 1, 'terminal_id' => 1]));
    }

    protected function tearDown(): void { DB::purge('sqlite'); parent::tearDown(); }

    private function permissions($allow = null, $page = true, $parent = true): array
    {
        return [['name' => 'ticketing', 'allow' => $parent, 'childs' => [
            ['name' => 'bookings', 'allow' => $page, 'buttons' => $allow === null ? [] : [['name' => BookingPermissions::BOOK, 'allow' => $allow]]],
        ]]];
    }

    private function legacyRole($allow = null, $page = true, $parent = true, $name = 'Cashier'): void
    {
        DB::table('roles')->updateOrInsert(['id' => 1], ['name' => $name, 'company_id' => 1,
            'permissions' => json_encode($this->permissions($allow, $page, $parent))]);
    }

    public function test_legacy_access_defaults_on_in_serialized_user_role_without_database_changes(): void
    {
        $raw = DB::table('roles')->value('permissions');
        $this->assertTrue(BookingPermissions::canBook());
        $serialized = Auth::user()->load('role')->toArray();
        $this->assertTrue($serialized['role']['permissions'][0]['childs'][0]['buttons'][0]['allow']);
        $this->assertSame($raw, DB::table('roles')->value('permissions'));
        $this->legacyRole(null, false);
        $this->assertFalse(BookingPermissions::canBook());
        $this->legacyRole(null, true, false);
        $this->assertFalse(BookingPermissions::canBook());
    }

    public function test_explicit_denial_survives_save_reload_and_terminal_switch_and_admin_is_allowed(): void
    {
        $this->legacyRole(false);
        $role = Role::find(1); $role->save();
        $this->assertFalse(BookingPermissions::canBook());
        Auth::user()->terminal_id = 99;
        $this->assertFalse(BookingPermissions::canBook());
        $this->assertFalse(Role::find(1)->permissions[0]['childs'][0]['buttons'][0]['allow']);
        $this->legacyRole(false, true, true, 'Admin');
        $this->assertTrue(BookingPermissions::canBook());
        $this->assertTrue(Role::find(1)->permissions[0]['childs'][0]['buttons'][0]['allow']);
        $this->legacyRole(false);
        Auth::user()->is_super_admin = 1;
        $this->assertTrue(BookingPermissions::canBook());
    }

    public function test_disabled_page_parent_and_foreign_company_cannot_use_enabled_action(): void
    {
        $this->legacyRole(true, false); $this->assertFalse(BookingPermissions::canBook());
        $this->legacyRole(true, true, false); $this->assertFalse(BookingPermissions::canBook());
        $this->legacyRole(true); Auth::user()->company_id = 2;
        $this->assertFalse(BookingPermissions::canBook());
    }

    public function test_denied_booking_and_confirmation_stop_before_any_ticket_invoice_or_payment_work(): void
    {
        $this->legacyRole(false);
        // No ticket/invoice tables exist: any attempt to reach mutation work fails this test.
        foreach ([['type' => 'booked'], ['type' => 'advance booking', 'flag' => 1, 'alreadyBookedId' => [18]],
            ['rc_flag' => 1], ['type' => 'reschedule'], []] as $payload) {
            try {
                app(BookingController::class)->store(new Request($payload));
                $this->fail('Expected reservation-only authorization failure.');
            } catch (HttpResponseException $e) {
                $this->assertSame(403, $e->getResponse()->getStatusCode());
                $this->assertStringContainsString(BookingPermissions::MESSAGE, $e->getResponse()->getContent());
            }
        }
        try {
            app(BookingController::class)->revertOverIssueSeat(new Request(['id' => 18]));
            $this->fail('A reservation-only user must not restore a paid ticket.');
        } catch (HttpResponseException $e) { $this->assertSame(403, $e->getResponse()->getStatusCode()); }
    }

    public function test_reservation_remains_allowed_and_enabled_bookings_reach_normal_validation(): void
    {
        foreach ([[false, 'advance booking', 0], [true, 'booked', 0], [true, 'advance booking', 1], [null, 'booked', 0]] as [$allowed, $type, $flag]) {
            $this->legacyRole($allowed);
            try {
                app(BookingController::class)->store(new Request(['type' => $type, 'flag' => $flag, 'discount' => -1]));
                $this->fail('Expected ordinary booking validation, not an authorization denial.');
            } catch (ValidationException $e) { $this->assertArrayHasKey('discount', $e->errors()); }
        }
    }

    public function test_role_editor_defaults_and_round_trips_checked_and_unchecked_permission(): void
    {
        Role::create(['id' => 2, 'company_id' => 1, 'name' => 'Role manager', 'permissions' => [
            ['name' => 'users', 'allow' => true, 'childs' => [['name' => 'roles', 'allow' => true,
                'buttons' => [['name' => 'edit-role', 'allow' => true]]]]],
        ]]);
        Auth::user()->role_id = 2;
        $controller = app(RoleController::class);
        $view = $controller->role(new Request(['id' => 1]))->getData(true);
        $this->assertTrue($view['permissions'][0]['childs'][0]['buttons'][0]['allow']);
        foreach ([false, true, false] as $allow) {
            $response = $controller->update(new Request(['id' => 1, 'name' => 'Cashier', 'permissions' => $this->permissions($allow)]));
            $this->assertSame(201, $response->getStatusCode());
            $view = $controller->role(new Request(['id' => 1]))->getData(true);
            $this->assertSame($allow, $view['permissions'][0]['childs'][0]['buttons'][0]['allow']);
            Auth::user()->role_id = 1; $this->assertSame($allow, BookingPermissions::canBook());
            Auth::user()->role_id = 2;
        }
    }
}
