<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RefineryEmployeeTest extends TestCase
{
    public function test_refinery_employee_classification_uses_hapis_location(): void
    {
        $employee = new Employee([
            'source_location_id' => Employee::REFINERY_SOURCE_LOCATION_ID,
        ]);
        $user = new User(['role' => 'employee']);
        $user->setRelation('employee', $employee);

        $this->assertTrue($user->isRefineryEmployee());
    }

    public function test_other_employee_locations_and_roles_are_not_refinery_accounts(): void
    {
        $employee = new Employee(['source_location_id' => 2000]);
        $employeeAccount = new User(['role' => 'employee']);
        $employeeAccount->setRelation('employee', $employee);

        $adminAccount = new User(['role' => 'admin']);
        $adminAccount->setRelation('employee', new Employee([
            'source_location_id' => Employee::REFINERY_SOURCE_LOCATION_ID,
        ]));

        $this->assertFalse($employeeAccount->isRefineryEmployee());
        $this->assertFalse($adminAccount->isRefineryEmployee());
    }

    public function test_refinery_employee_login_redirects_directly_to_refinery_dashboard(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('epf_no')->unique();
            $table->unsignedInteger('source_location_id')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->foreignId('employee_id')->nullable();
            $table->string('epf_number')->nullable();
            $table->boolean('is_locked')->default(false);
            $table->unsignedInteger('failed_login_attempts')->default(0);
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
        });

        $employeeId = DB::table('employees')->insertGetId([
            'epf_no' => '12345',
            'source_location_id' => Employee::REFINERY_SOURCE_LOCATION_ID,
        ]);

        DB::table('users')->insert([
            'name' => 'Refinery Employee',
            'email' => 'refinery@example.test',
            'password' => Hash::make('Password123!'),
            'role' => ' Employee ',
            'employee_id' => $employeeId,
            'epf_number' => '12345',
            'is_locked' => false,
            'failed_login_attempts' => 0,
        ]);

        $response = $this
            ->withSession([
                'url.intended' => route('main.dashboard'),
            ])
            ->post(route('login'), [
                'email' => 'refinery@example.test',
                'password' => 'Password123!',
            ]);

        $response->assertRedirect(route('refinery.dashboard'));
    }

    public function test_source_location_migration_backfills_employee_records(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->string('epf_no')->unique();
        });

        Schema::create('cpc_master_employees', function (Blueprint $table) {
            $table->id();
            $table->string('source_epf_no')->unique();
            $table->unsignedInteger('source_location_id')->nullable();
        });

        DB::table('employees')->insert([
            'epf_no' => '12345',
        ]);

        DB::table('cpc_master_employees')->insert([
            'source_epf_no' => 'EPF12345',
            'source_location_id' => Employee::REFINERY_SOURCE_LOCATION_ID,
        ]);

        $migration = require base_path(
            'database/migrations/2026_12_09_000001_add_source_location_id_to_employees_table.php'
        );
        $migration->up();

        $this->assertSame(
            Employee::REFINERY_SOURCE_LOCATION_ID,
            (int) DB::table('employees')
                ->where('epf_no', '12345')
                ->value('source_location_id')
        );

        $migration->down();

        $this->assertFalse(
            Schema::hasColumn('employees', 'source_location_id')
        );
    }
}
