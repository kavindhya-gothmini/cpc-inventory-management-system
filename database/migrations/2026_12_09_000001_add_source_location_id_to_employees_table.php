<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->unsignedInteger('source_location_id')
                ->nullable()
                ->index();
        });

        if (! Schema::hasTable('cpc_master_employees')) {
            return;
        }

        DB::table('cpc_master_employees')
            ->whereNotNull('source_location_id')
            ->select(['id', 'source_epf_no', 'source_location_id'])
            ->orderBy('id')
            ->chunkById(500, function ($sourceEmployees) {
                foreach ($sourceEmployees->groupBy('source_location_id') as $locationId => $employees) {
                    $epfNumbers = $employees->pluck('source_epf_no')
                        ->map(function ($epfNumber) {
                            return preg_replace('/^EPF/i', '', $epfNumber);
                        });

                    DB::table('employees')
                        ->whereIn('epf_no', $epfNumbers)
                        ->update([
                            'source_location_id' => (int) $locationId,
                        ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropIndex(['source_location_id']);
            $table->dropColumn('source_location_id');
        });
    }
};
