<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\EmployeeLoginController;
use App\Models\Employee;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeLoginMasterCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_active')->default(true);
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('name');
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('epf_number')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('role');
            $table->string('password');
            $table->boolean('is_locked')->default(false);
            $table->unsignedInteger('failed_login_attempts')->default(0);
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cpc_master_employees', function (Blueprint $table) {
            $table->id();
            $table->string('source_epf_no')->unique();
            $table->string('name_with_initials')->nullable();
            $table->string('full_name')->nullable();
            $table->boolean('is_available')->nullable();
            $table->string('source_designation_id')->nullable();
            $table->unsignedInteger('source_sub_function_id')->nullable();
            $table->unsignedInteger('source_function_id')->nullable();
            $table->unsignedInteger('source_location_id')->nullable();
        });

        Schema::create('cpc_master_designations', function (Blueprint $table) {
            $table->string('source_designation_id')->primary();
            $table->string('designation_name')->nullable();
        });

        Schema::create('cpc_master_sub_functions', function (Blueprint $table) {
            $table->unsignedInteger('source_sub_function_id')->primary();
            $table->string('sub_function_name')->nullable();
        });

        Schema::create('cpc_master_functions', function (Blueprint $table) {
            $table->unsignedInteger('source_function_id')->primary();
            $table->string('function_name')->nullable();
        });

        Schema::create('cpc_master_locations', function (Blueprint $table) {
            $table->unsignedInteger('source_location_id')->primary();
            $table->string('location_name')->nullable();
            $table->unsignedBigInteger('local_branch_id')->nullable();
        });

        DB::table('cpc_master_employees')->insert([
            'source_epf_no' => '10360',
            'full_name' => 'Cache Employee',
            'is_available' => true,
            'source_designation_id' => 'D1',
            'source_sub_function_id' => 2,
            'source_function_id' => 3,
            'source_location_id' => 1000,
        ]);
        DB::table('cpc_master_designations')->insert([
            'source_designation_id' => 'D1',
            'designation_name' => 'Engineer',
        ]);
        DB::table('cpc_master_sub_functions')->insert([
            'source_sub_function_id' => 2,
            'sub_function_name' => 'IT',
        ]);
        DB::table('cpc_master_functions')->insert([
            'source_function_id' => 3,
            'function_name' => 'Technology',
        ]);
        DB::table('cpc_master_locations')->insert([
            'source_location_id' => 1000,
            'location_name' => 'Refinery',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'cpc_master_employees',
            'cpc_master_designations',
            'cpc_master_sub_functions',
            'cpc_master_functions',
            'cpc_master_locations',
            'users',
            'departments',
            'branches',
            'employees',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_employee_login_search_reads_the_local_cpc_master_cache(): void
    {
        $request = Request::create(
            '/admin/users/create-employee-login',
            'GET',
            ['epf_no' => '10360']
        );

        $view = app(EmployeeLoginController::class)->create($request);
        $sourceEmployee = $view->getData()['sourceEmployee'];

        $this->assertSame('10360', $sourceEmployee->epf_no);
        $this->assertSame('Cache Employee', $sourceEmployee->employee_name);
        $this->assertSame('Engineer', $sourceEmployee->designation);
        $this->assertSame('Technology', $sourceEmployee->function_name);
        $this->assertSame('IT', $sourceEmployee->sub_function);
        $this->assertSame('Refinery', $sourceEmployee->source_location_name);
    }

    public function test_login_can_be_created_when_employee_has_no_department(): void
    {
        DB::table('branches')->insert([
            'id' => 1,
            'name' => 'Refinery',
            'is_active' => true,
        ]);
        DB::table('employees')->insert([
            'epf_no' => '10360',
            'name' => 'Local Employee',
            'branch_id' => 1,
            'department_id' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $request = Request::create(
            '/admin/users/create-employee-login',
            'POST',
            [
                'epf_no' => '10360',
                'branch_verified' => '1',
                'email' => 'employee@example.com',
                'password' => 'ValidPassword123!',
                'password_confirmation' => 'ValidPassword123!',
            ]
        );

        app(EmployeeLoginController::class)->store($request);

        $this->assertDatabaseHas('users', [
            'epf_number' => '10360',
            'employee_id' => 1,
            'branch_id' => 1,
            'role' => 'employee',
        ]);
        $this->assertSame(
            Employee::REFINERY_SOURCE_LOCATION_ID,
            (int) DB::table('employees')
                ->where('epf_no', '10360')
                ->value('source_location_id')
        );
    }
}
