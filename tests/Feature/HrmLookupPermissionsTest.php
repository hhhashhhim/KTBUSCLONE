<?php

namespace Tests\Feature;

use App\Http\Controllers\Hrm\Department\DepartmentController;
use App\Http\Controllers\Hrm\Designation\DesignationController;
use App\Http\Controllers\Hrm\Employee\EmployeeController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HrmLookupPermissionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'hrm_lookup_test', 'database.connections.hrm_lookup_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::setDefaultConnection('hrm_lookup_test');
        Schema::clearResolvedInstance('db.schema');

        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('role_id');
            $table->string('name');
            $table->string('contact')->nullable();
            $table->unsignedInteger('terminal_id')->nullable();
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->string('name');
            $table->text('permissions');
            $table->softDeletes();
        });
        Schema::create('cities', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('companies', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('terminals', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('city_id');
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('departments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('terminal_id');
            $table->string('name');
            $table->softDeletes();
        });
        Schema::create('designations', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('terminal_id');
            $table->unsignedInteger('department_id');
            $table->string('name');
            $table->softDeletes();
        });

        DB::table('users')->insert(['id' => 1, 'company_id' => 1, 'role_id' => 1, 'name' => 'HR user']);
        DB::table('roles')->insert([
            ['id' => 1, 'company_id' => 1, 'name' => 'HR staff', 'permissions' => '[]'],
            ['id' => 2, 'company_id' => 1, 'name' => 'Booking staff', 'permissions' => '[]'],
            ['id' => 3, 'company_id' => 2, 'name' => 'Other company', 'permissions' => '[]'],
        ]);
        DB::table('cities')->insert(['id' => 1, 'name' => 'Rawalpindi']);
        DB::table('companies')->insert(['id' => 1, 'name' => 'Kainat Travels']);
        DB::table('terminals')->insert([
            ['id' => 1, 'company_id' => 1, 'city_id' => 1, 'name' => 'Main terminal'],
            ['id' => 2, 'company_id' => 2, 'city_id' => 1, 'name' => 'Other terminal'],
        ]);
        DB::table('departments')->insert([
            ['id' => 1, 'company_id' => 1, 'terminal_id' => 1, 'name' => 'Operations'],
            ['id' => 2, 'company_id' => 2, 'terminal_id' => 2, 'name' => 'Other department'],
        ]);
        DB::table('designations')->insert([
            ['id' => 1, 'company_id' => 1, 'terminal_id' => 1, 'department_id' => 1, 'name' => 'Driver'],
            ['id' => 2, 'company_id' => 2, 'terminal_id' => 2, 'department_id' => 2, 'name' => 'Other designation'],
        ]);
        Auth::setUser(User::find(1));
    }

    private function allowOnly(string $module, bool $addEmployee = false): void
    {
        $children = [];
        foreach (['employees', 'departments', 'designations', 'leaves'] as $name) {
            $children[] = [
                'name' => $name,
                'allow' => $name === $module,
                'buttons' => $name === 'employees'
                    ? [['name' => 'add-employee', 'allow' => $addEmployee]] : [],
            ];
        }
        DB::table('roles')->where('id', 1)->update(['permissions' => json_encode([
            ['name' => 'hrm', 'allow' => true, 'childs' => $children],
        ])]);
    }

    public function test_employee_access_includes_only_company_scoped_form_lookups(): void
    {
        $this->allowOnly('employees');
        $options = app(EmployeeController::class)->formOptions()->getData(true);
        $this->assertSame([1], array_column($options['terminals'], 'id'));
        $this->assertSame([1], array_column($options['departments'], 'id'));
        $this->assertSame([], $options['roles']);

        $departments = app(DepartmentController::class)->selective(new Request(['id' => 1]));
        $designations = app(DesignationController::class)->selective(new Request(['id' => 1]));
        $this->assertSame([1], $departments->pluck('id')->all());
        $this->assertSame([1], $designations->pluck('id')->all());
        $this->assertSame(403, app(DepartmentController::class)->index()->status());

        $this->allowOnly('employees', true);
        $roles = app(EmployeeController::class)->formOptions()->getData(true)['roles'];
        $this->assertSame([1, 2], array_column($roles, 'id'));
        $this->assertSame(['id', 'name'], array_keys($roles[0]));
    }

    public function test_designation_access_can_read_department_and_terminal_options(): void
    {
        $this->allowOnly('designations');
        $this->assertSame([1], app(DepartmentController::class)->index()->pluck('id')->all());
        $this->assertSame([1], app(DepartmentController::class)->allTerminals()->pluck('id')->all());
        $this->assertSame(403, app(EmployeeController::class)->formOptions()->status());
    }

    public function test_editing_employee_does_not_clear_their_account_role(): void
    {
        $this->allowOnly('employees');
        $permissions = json_decode(DB::table('roles')->where('id', 1)->value('permissions'), true);
        $permissions[0]['childs'][0]['buttons'][] = ['name' => 'edit-employee', 'allow' => true];
        DB::table('roles')->where('id', 1)->update(['permissions' => json_encode($permissions)]);

        Schema::create('employees', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('user_id');
            foreach (['name', 'f_name', 'cnic', 'contact', 'address', 'reference', 'hiring_date',
                'dob', 'salary', 'salary_type', 'working_days', 'paid_leaves', 'blood_group',
                'emergency_contact', 'job_description', 'department_id', 'designation_id',
                'status', 'terminal_id'] as $column) {
                $table->text($column)->nullable();
            }
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('activity_by');
            $table->unsignedInteger('company_id');
            $table->text('message');
            $table->string('requested_host')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        DB::table('employees')->insert(['id' => 1, 'company_id' => 1, 'user_id' => 1, 'name' => 'Old name']);

        app(EmployeeController::class)->update(new Request([
            'id' => 1, 'userId' => 1, 'EmployeeName' => 'New name',
            'EmployeeContact' => '03001234567', 'EmployeeCNIC' => '1234512345671',
            'EmployeeDob' => '1990-01-01', 'EmployeeTerminal' => 1,
        ]));

        $this->assertSame(1, (int) DB::table('users')->where('id', 1)->value('role_id'));
        $this->assertSame('New name', DB::table('users')->where('id', 1)->value('name'));
    }
}
