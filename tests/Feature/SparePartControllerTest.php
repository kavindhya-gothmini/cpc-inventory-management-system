<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\SparePartController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SparePartControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('spare_parts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('branch_id');
            $table->string('part_code');
            $table->string('part_name');
            $table->string('category')->nullable();
            $table->text('description')->nullable();
            $table->string('supplier_name')->nullable();
            $table->string('supplier_reference')->nullable();
            $table->unsignedInteger('quantity')->default(0);
            $table->unsignedInteger('minimum_stock')->default(0);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->date('warranty_start')->nullable();
            $table->date('warranty_end')->nullable();
            $table->string('location')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('spare_parts');

        parent::tearDown();
    }

    public function test_stock_filter_uses_view_parameter_and_is_branch_scoped(): void
    {
        $lowStock = $this->createPart(1, 'LOW', 2, 2);
        $this->createPart(1, 'AVAILABLE', 8, 2);
        $this->createPart(2, 'OTHER-BRANCH', 1, 2);

        $data = $this->indexData(['stock' => 'low']);

        $this->assertSame(
            [$lowStock],
            $data['spareParts']->getCollection()
                ->pluck('part_code')
                ->all()
        );
        $this->assertSame(2, $data['totalParts']);
    }

    public function test_warranty_filters_match_the_displayed_options(): void
    {
        $noWarranty = $this->createPart(1, 'NO-WARRANTY', 1, 0);
        $expiring = $this->createPart(1, 'EXPIRING', 1, 0, [
            'warranty_start' => now()->subMonths(2)->toDateString(),
            'warranty_end' => now()->addDays(10)->toDateString(),
        ]);
        $this->createPart(1, 'ACTIVE', 1, 0, [
            'warranty_start' => now()->subMonths(2)->toDateString(),
            'warranty_end' => now()->addDays(60)->toDateString(),
        ]);

        $noneData = $this->indexData(['warranty' => 'none']);
        $expiringData = $this->indexData(['warranty' => 'expiring']);

        $this->assertSame(
            [$noWarranty],
            $noneData['spareParts']->getCollection()
                ->pluck('part_code')
                ->all()
        );
        $this->assertSame(
            [$expiring],
            $expiringData['spareParts']->getCollection()
                ->pluck('part_code')
                ->all()
        );
    }

    private function indexData(array $query): array
    {
        $request = Request::create('/admin/inventory/repairs/spare-parts', 'GET', $query);
        $user = new User([
            'role' => 'admin',
            'branch_id' => 1,
        ]);
        $request->setUserResolver(fn () => $user);

        return app(SparePartController::class)
            ->index($request)
            ->getData();
    }

    private function createPart(
        int $branchId,
        string $partCode,
        int $quantity,
        int $minimumStock,
        array $overrides = []
    ): string {
        DB::table('spare_parts')->insert(array_merge([
            'branch_id' => $branchId,
            'part_code' => $partCode,
            'part_name' => $partCode,
            'quantity' => $quantity,
            'minimum_stock' => $minimumStock,
            'unit_price' => 1,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return $partCode;
    }
}
