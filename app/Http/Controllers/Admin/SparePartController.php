<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\SparePart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SparePartController extends Controller
{
    /**
     * Display spare parts.
     */
    public function index(Request $request): View
    {
        $baseQuery = $this->scopedSparePartsQuery($request->user());
        $query = clone $baseQuery;

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */
        if ($request->filled('search')) {

            $search = trim($request->search);

            $query->where(function ($q) use ($search) {

                $q->where('part_code', 'like', "%{$search}%")
                    ->orWhere('part_name', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%")
                    ->orWhere('supplier_name', 'like', "%{$search}%")
                    ->orWhere('supplier_reference', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%");

            });
        }

        /*
        |--------------------------------------------------------------------------
        | Category Filter
        |--------------------------------------------------------------------------
        */
        if ($request->filled('category')) {

            $query->where(
                'category',
                $request->category
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Status Filter
        |--------------------------------------------------------------------------
        */
        if ($request->filled('status')) {

            $query->where(
                'status',
                $request->status
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Stock Filter
        |--------------------------------------------------------------------------
        */
        if ($request->filled('stock')) {

            if ($request->input('stock') === 'low') {

                $query->whereColumn(
                    'quantity',
                    '<=',
                    'minimum_stock'
                );
            }

            if ($request->input('stock') === 'out') {

                $query->where(
                    'quantity',
                    0
                );
            }

            if ($request->input('stock') === 'available') {

                $query->where(
                    'quantity',
                    '>',
                    0
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Warranty Filter
        |--------------------------------------------------------------------------
        */
        if ($request->filled('warranty')) {

            if ($request->input('warranty') === 'active') {

                $query->where(function ($q) {

                    $q->where(function ($warrantyQuery) {
                        $warrantyQuery->whereNotNull('warranty_start')
                            ->whereNull('warranty_end');
                    })->orWhereDate(
                        'warranty_end',
                        '>',
                        now()->addDays(30)->toDateString()
                    );
                });
            }

            if ($request->input('warranty') === 'expired') {

                $query->whereNotNull('warranty_end')
                    ->whereDate(
                        'warranty_end',
                        '<',
                        now()->toDateString()
                    );
            }

            if ($request->input('warranty') === 'expiring') {

                $query->whereNotNull('warranty_end')
                    ->whereBetween(
                        'warranty_end',
                        [
                            now()->toDateString(),
                            now()->addDays(30)->toDateString(),
                        ]
                    );
            }

            if ($request->input('warranty') === 'none') {

                $query->whereNull('warranty_start')
                    ->whereNull('warranty_end');
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Categories
        |--------------------------------------------------------------------------
        */
        $categories = (clone $baseQuery)
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        /*
        |--------------------------------------------------------------------------
        | Statistics
        |--------------------------------------------------------------------------
        */
        $totalParts = (clone $baseQuery)->count();

        $activeParts = (clone $baseQuery)->where(
            'status',
            'active'
        )->count();

        $inactiveParts = (clone $baseQuery)->where(
            'status',
            'inactive'
        )->count();

        $lowStockParts = (clone $baseQuery)->whereColumn(
            'quantity',
            '<=',
            'minimum_stock'
        )->count();

        $outOfStockParts = (clone $baseQuery)->where(
            'quantity',
            0
        )->count();

        $totalStock = (clone $baseQuery)->sum('quantity');

        $totalStockValue = (clone $baseQuery)
            ->selectRaw(
                'COALESCE(SUM(quantity * unit_price), 0) as total'
            )
            ->value('total');

        /*
        |--------------------------------------------------------------------------
        | Paginated Spare Parts
        |--------------------------------------------------------------------------
        */
        $spareParts = $query
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view(
            'admin.inventory.repairs.spare-parts.index',
            compact(
                'spareParts',
                'categories',
                'totalParts',
                'activeParts',
                'inactiveParts',
                'lowStockParts',
                'outOfStockParts',
                'totalStock',
                'totalStockValue'
            )
        );
    }

    /**
     * Show create form.
     */
    public function create(Request $request): View
    {
        $this->ensureUsableBranch($request->user());

        $branches = $this->availableBranches($request->user());

        return view(
            'admin.inventory.repairs.spare-parts.create',
            compact('branches')
        );
    }

    /**
     * Store spare part.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->enforceRequestBranch($request);

        $validated = $request->validate(
            $this->validationRules($request)
        );

        DB::transaction(function () use ($validated) {

            $quantity = (int) $validated['quantity'];

            /*
            |--------------------------------------------------------------------------
            | Create Spare Part
            |--------------------------------------------------------------------------
            */
            $sparePart = SparePart::create($validated);

            /*
            |--------------------------------------------------------------------------
            | Initial Stock Movement
            |--------------------------------------------------------------------------
            */
            if ($quantity > 0) {

                $sparePart->stockMovements()->create([

                    'movement_type' => 'stock_in',

                    'quantity' => $quantity,

                    'quantity_before' => 0,

                    'quantity_after' => $quantity,

                    'reference' => 'INITIAL-STOCK',

                    'remarks' => 'Initial stock received when spare part was created.',

                ]);
            }
        });

        return redirect()
            ->route('admin.inventory.repairs.spare-parts.index')
            ->with(
                'success',
                'Spare part created successfully.'
            );
    }

    /**
     * Display spare part.
     */
    public function show(SparePart $sparePart): View
    {
        $this->ensureBranchAccess($sparePart);

        $recentMovements = $sparePart
            ->stockMovements()
            ->with('repair')
            ->latest()
            ->limit(20)
            ->get();

        $recentUsage = $sparePart
            ->repairSpareParts()
            ->with('repair.item')
            ->latest()
            ->limit(20)
            ->get();

        $sparePart->setRelation('stockMovements', $recentMovements);
        $sparePart->setRelation('repairSpareParts', $recentUsage);

        return view(
            'admin.inventory.repairs.spare-parts.show',
            compact(
                'sparePart',
                'recentMovements',
                'recentUsage'
            )
        );
    }

    /**
     * Show edit form.
     */
    public function edit(Request $request, SparePart $sparePart): View
    {
        $this->ensureBranchAccess($sparePart);
        $this->ensureUsableBranch($request->user());

        $branches = $this->availableBranches($request->user());

        return view(
            'admin.inventory.repairs.spare-parts.edit',
            compact('sparePart', 'branches')
        );
    }

    /**
     * Update spare part.
     */
    public function update(
        Request $request,
        SparePart $sparePart
    ): RedirectResponse {
        $this->ensureBranchAccess($sparePart);
        $this->enforceRequestBranch($request);

        $validated = $request->validate(
            $this->validationRules($request, $sparePart)
        );

        DB::transaction(function () use (
            $validated,
            $sparePart
        ) {
            $lockedSparePart = SparePart::query()
                ->lockForUpdate()
                ->findOrFail($sparePart->id);

            $this->ensureBranchAccess($lockedSparePart);

            if (
                (int) $lockedSparePart->branch_id
                        !== (int) $validated['branch_id']
                && $lockedSparePart->repairSpareParts()->exists()
            ) {
                abort(
                    422,
                    'A spare part already used in repairs cannot be moved to another branch.'
                );
            }

            $oldQuantity = (int) $lockedSparePart->quantity;
            $newQuantity = (int) $validated['quantity'];

            $lockedSparePart->update($validated);

            if ($oldQuantity !== $newQuantity) {
                $difference = abs($newQuantity - $oldQuantity);

                $lockedSparePart->stockMovements()->create([
                    'movement_type' => 'adjustment',
                    'quantity' => $difference,
                    'quantity_before' => $oldQuantity,
                    'quantity_after' => $newQuantity,
                    'reference' => 'MANUAL-ADJUSTMENT',
                    'remarks' => 'Stock quantity adjusted from '
                        .$oldQuantity
                        .' to '
                        .$newQuantity
                        .'.',
                ]);
            }
        });

        return redirect()
            ->route(
                'admin.inventory.repairs.spare-parts.show',
                $sparePart
            )
            ->with(
                'success',
                'Spare part updated successfully.'
            );
    }

    /**
     * Delete spare part.
     */
    public function destroy(
        SparePart $sparePart
    ): RedirectResponse {
        $this->ensureBranchAccess($sparePart);

        DB::transaction(function () use ($sparePart) {
            $lockedSparePart = SparePart::query()
                ->lockForUpdate()
                ->findOrFail($sparePart->id);

            $this->ensureBranchAccess($lockedSparePart);

            if ($lockedSparePart->repairSpareParts()->exists()) {
                abort(
                    422,
                    'This spare part cannot be deleted because it has already been used in a repair.'
                );
            }

            $lockedSparePart->delete();
        });

        return redirect()
            ->route('admin.inventory.repairs.spare-parts.index')
            ->with('success', 'Spare part deleted successfully.');
    }

    /**
     * Build branch-scoped spare-part validation rules.
     *
     * @return array<string, array<int, mixed>>
     */
    private function validationRules(
        Request $request,
        ?SparePart $sparePart = null
    ): array {
        return [
            'branch_id' => [
                'required',
                'integer',
                'exists:branches,id',
            ],
            'part_code' => [
                'required',
                'string',
                'max:100',
                Rule::unique('spare_parts', 'part_code')
                    ->where(fn ($query) => $query->where(
                        'branch_id',
                        $request->input('branch_id')
                    ))
                    ->ignore($sparePart?->id),
            ],
            'part_name' => ['required', 'string', 'max:200'],
            'category' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'supplier_name' => ['nullable', 'string', 'max:200'],
            'supplier_reference' => ['nullable', 'string', 'max:150'],
            'quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'minimum_stock' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'unit_price' => [
                'required',
                'numeric',
                'min:0',
                'max:9999999999.99',
            ],
            'warranty_start' => ['nullable', 'date'],
            'warranty_end' => [
                'nullable',
                'date',
                'after_or_equal:warranty_start',
            ],
            'location' => ['nullable', 'string', 'max:200'],
            'status' => ['required', 'in:active,inactive'],
        ];
    }

    private function scopedSparePartsQuery($user)
    {
        $query = SparePart::query();

        if ($this->isGlobalSuperAdmin($user)) {
            return $query;
        }

        $branchId = $this->resolveUserBranchId($user);

        if ($branchId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('branch_id', $branchId);
    }

    private function ensureBranchAccess(SparePart $sparePart): void
    {
        $user = auth()->user();

        abort_unless($user, 403);

        if ($this->isGlobalSuperAdmin($user)) {
            return;
        }

        $branchId = $this->resolveUserBranchId($user);

        abort_unless(
            $branchId !== null
                && (int) $sparePart->branch_id === $branchId,
            404
        );
    }

    private function enforceRequestBranch(Request $request): void
    {
        $user = $request->user();

        abort_unless($user, 403);

        if ($this->isGlobalSuperAdmin($user)) {
            return;
        }

        $branchId = $this->resolveUserBranchId($user);

        abort_if($branchId === null, 403, 'Your account has no assigned branch.');

        $request->merge(['branch_id' => $branchId]);
    }

    private function ensureUsableBranch($user): void
    {
        if (! $this->isGlobalSuperAdmin($user)) {
            abort_if(
                $this->resolveUserBranchId($user) === null,
                403,
                'Your account has no assigned branch.'
            );
        }
    }

    private function availableBranches($user)
    {
        if ($this->isGlobalSuperAdmin($user)) {
            return Branch::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get();
        }

        $branchId = $this->resolveUserBranchId($user);

        return Branch::query()
            ->whereKey($branchId)
            ->orderBy('name')
            ->get();
    }

    private function resolveUserBranchId($user): ?int
    {
        $branchId = $user?->branch_id
            ?? $user?->employee?->branch_id;

        return $branchId === null ? null : (int) $branchId;
    }

    private function isGlobalSuperAdmin($user): bool
    {
        return strtolower((string) $user?->role) === 'super_admin'
            && $this->resolveUserBranchId($user) === null;
    }
}
