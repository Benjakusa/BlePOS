<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\Shop;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TableController extends Controller
{
    /**
     * Display restaurant floor plan and table list.
     */
    public function index(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $query = DiningTable::query()
            ->where('tenant_id', $tenant->id)
            ->with(['shop', 'currentSale']);

        if ($request->filled('shop_id')) {
            $query->where('shop_id', $request->integer('shop_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('zone')) {
            $query->where('zone', $request->input('zone'));
        }

        $tables = $query->orderBy('zone')->get()->sort(function (DiningTable $left, DiningTable $right): int {
            $zoneOrder = strcmp($left->zone, $right->zone);
            if ($zoneOrder !== 0) {
                return $zoneOrder;
            }

            return (int) preg_replace('/\\D+/', '', $left->code) <=> (int) preg_replace('/\\D+/', '', $right->code);
        })->values();
        $shops = Shop::query()->where('tenant_id', $tenant->id)->orderBy('name')->get();
        $zones = DiningTable::query()->where('tenant_id', $tenant->id)->distinct()->pluck('zone');
        $nextTableNumbersByShop = [];
        foreach ($shops as $shop) {
            $nextTableNumbersByShop[$shop->id] = $this->resolveNextTableNumber((int) $tenant->id, (int) $shop->id);
        }

        // Floor plan stats
        $stats = [
            'total' => $tables->count(),
            'available' => $tables->where('status', 'available')->count(),
            'occupied' => $tables->where('status', 'occupied')->count(),
            'reserved' => $tables->where('status', 'reserved')->count(),
            'total_seats' => $tables->sum('seating_capacity'),
        ];

        return view('tenant.tables.index', [
            'tenant' => $tenant,
            'tables' => $tables,
            'shops' => $shops,
            'zones' => $zones,
            'stats' => $stats,
            'nextTableNumbersByShop' => $nextTableNumbersByShop,
        ]);
    }

    /**
     * Store newly created numbered dining tables (1 through max, or continuing sequentially).
     */
    public function store(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $validated = $request->validate([
            'shop_id' => ['required', 'integer', Rule::exists('shops', 'id')->where('tenant_id', $tenant->id)],
            'number_of_tables' => ['required', 'integer', 'min:1', 'max:200'],
            'tables' => ['nullable', 'array'],
            'tables.*.seating_capacity' => ['required_with:tables', 'integer', 'min:1', 'max:50'],
            'tables.*.color' => ['required_with:tables', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'seating_capacity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'zone' => ['required', 'string', 'max:64'],
            'status' => ['required', 'string', Rule::in(['available', 'occupied', 'reserved', 'cleaning'])],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'number_of_tables.required' => 'Number of tables is required.',
            'number_of_tables.min' => 'Create at least 1 table.',
            'number_of_tables.max' => 'You can create up to 200 tables at a time.',
            'tables.*.seating_capacity.required_with' => 'Enter the seat capacity for each table.',
            'tables.*.color.required_with' => 'Choose a color for each table.',
            'tables.*.color.regex' => 'Each table color must be a valid hex color.',
            'color.regex' => 'Table color must be a valid hex color.',
        ]);

        $numberOfTables = (int) $validated['number_of_tables'];
        $submittedTables = $validated['tables'] ?? null;
        if (is_array($submittedTables) && count($submittedTables) !== $numberOfTables) {
            throw ValidationException::withMessages([
                'number_of_tables' => 'Set the seats and color for every table in this batch.',
            ]);
        }

        $defaultSeats = (int) ($validated['seating_capacity'] ?? 4);
        $defaultColor = strtoupper((string) ($validated['color'] ?? '#15803D'));
        $tableConfigs = is_array($submittedTables)
            ? array_values($submittedTables)
            : array_fill(0, $numberOfTables, [
                'seating_capacity' => $defaultSeats,
                'color' => $defaultColor,
            ]);

        $createdRange = DB::transaction(function () use ($tenant, $validated, $numberOfTables, $tableConfigs): array {
            Shop::query()->where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($validated['shop_id']);
            $firstNumber = $this->resolveNextTableNumber((int) $tenant->id, (int) $validated['shop_id']);
            $lastNumber = $firstNumber + $numberOfTables - 1;
            $newTables = [];
            for ($offset = 0; $offset < $numberOfTables; $offset++) {
                $number = $firstNumber + $offset;
                $tableOptions = $tableConfigs[$offset];
                $newTables[] = [
                    'tenant_id' => $tenant->id,
                    'shop_id' => $validated['shop_id'],
                    'name' => 'Table '.$number,
                    'code' => 'T-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT),
                    'zone' => $validated['zone'],
                    'seating_capacity' => (int) $tableOptions['seating_capacity'],
                    'color' => strtoupper((string) $tableOptions['color']),
                    'status' => $validated['status'],
                    'notes' => $validated['notes'] ?? null,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            DB::table('dining_tables')->insert($newTables);

            return [$firstNumber, $lastNumber];
        });

        return redirect()->route('tenant.tables.index')
            ->with('success', "Added {$numberOfTables} table(s), numbered {$createdRange[0]} through {$createdRange[1]}.");
    }

    private function resolveNextTableNumber(int $tenantId, int $shopId): int
    {
        $existingTables = DiningTable::query()
            ->where('tenant_id', $tenantId)
            ->where('shop_id', $shopId)
            ->get(['name', 'code']);

        $existingNumbers = [];
        foreach ($existingTables as $table) {
            if (preg_match('/^Table\s+0*(\d+)$/i', (string) $table->name, $matches)) {
                $existingNumbers[(int) $matches[1]] = true;
            }
            if (preg_match('/^T-0*(\d+)$/i', (string) $table->code, $matches)) {
                $existingNumbers[(int) $matches[1]] = true;
            }
        }

        return $existingNumbers === [] ? 1 : max(array_keys($existingNumbers)) + 1;
    }

    /**
     * Update table status (e.g. seated guests, occupied, freed, reserved).
     */
    public function updateStatus(Request $request, DiningTable $table): JsonResponse|RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');
        abort_unless((int) $table->tenant_id === (int) $tenant->id, 404);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(['available', 'occupied', 'reserved', 'cleaning'])],
            'guest_count' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $updateData = [
            'status' => $validated['status'],
            'notes' => $validated['notes'] ?? $table->notes,
        ];

        if ($validated['status'] === 'occupied') {
            $updateData['occupied_at'] = now();
            $updateData['guest_count'] = $validated['guest_count'] ?? $table->seating_capacity;
        } elseif ($validated['status'] === 'available') {
            $updateData['occupied_at'] = null;
            $updateData['guest_count'] = null;
            $updateData['current_sale_id'] = null;
        }

        $table->update($updateData);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'table' => $table->fresh(),
            ]);
        }

        return redirect()->route('tenant.tables.index')
            ->with('success', "Table {$table->name} updated to {$table->status}.");
    }

    /**
     * Delete a dining table.
     */
    public function destroy(DiningTable $table): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');
        abort_unless((int) $table->tenant_id === (int) $tenant->id, 404);

        $table->delete();

        return redirect()->route('tenant.tables.index')
            ->with('success', 'Dining table removed.');
    }
}
