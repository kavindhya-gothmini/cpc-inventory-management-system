<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\EmployeeController;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('name');
        });

        Schema::create('function_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('department_id');
            $table->string('name');
        });

        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('epf_no')->unique();
            $table->string('name');
            $table->string('designation')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('function_unit_id')->nullable();
            $table->unsignedInteger('source_location_id')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->timestamps();
        });

        Schema::create('cpc_master_employees', function (Blueprint $table) {
            $table->id();
            $table->string('source_epf_no')->unique();
            $table->unsignedInteger('source_location_id')->nullable();
        });

        DB::table('branches')->insert(['id' => 1, 'name' => 'Branch']);
        DB::table('departments')->insert([
            'id' => 1,
            'branch_id' => 1,
            'name' => 'Department',
        ]);
    }

    protected function tearDown(): void
    {
        Auth::forgetGuards();

        Schema::dropIfExists('cpc_master_employees');
        Schema::dropIfExists('employees');
        Schema::dropIfExists('function_units');
        Schema::dropIfExists('departments');
        Schema::dropIfExists('branches');

        parent::tearDown();
    }

    public function test_update_clears_stale_source_location_when_epf_is_not_in_cache(): void
    {
        $employee = Employee::create([
            'epf_no' => '12345',
            'name' => 'Employee',
            'branch_id' => 1,
            'department_id' => 1,
            'source_location_id' => Employee::REFINERY_SOURCE_LOCATION_ID,
        ]);

        $user = new User(['role' => 'super_admin']);
        Auth::setUser($user);

        $request = Request::create('/admin/employees/' . $employee->id, 'PUT', [
            'epf_no' => '54321',
            'name' => 'Employee',
            'branch_id' => 1,
            'department_id' => 1,
            'function_unit_id' => null,
            'email' => null,
            'phone' => null,
        ]);
        $request->setUserResolver(fn () => $user);

        app(EmployeeController::class)->update($request, $employee);

        $this->assertNull($employee->fresh()->source_location_id);
    }

    public function test_update_preserves_cached_location_when_epf_is_unchanged(): void
    {
        $employee = Employee::create([
            'epf_no' => '12345',
            'name' => 'Employee',
            'branch_id' => 1,
            'department_id' => 1,
            'source_location_id' => Employee::REFINERY_SOURCE_LOCATION_ID,
        ]);

        $user = new User(['role' => 'super_admin']);
        Auth::setUser($user);

        $request = Request::create('/admin/employees/' . $employee->id, 'PUT', [
            'epf_no' => '12345',
            'name' => 'Updated Employee',
            'branch_id' => 1,
            'department_id' => 1,
            'function_unit_id' => null,
            'email' => null,
            'phone' => null,
        ]);
        $request->setUserResolver(fn () => $user);

        app(EmployeeController::class)->update($request, $employee);

        $this->assertSame(
            Employee::REFINERY_SOURCE_LOCATION_ID,
            $employee->fresh()->source_location_id
        );
    }
}
