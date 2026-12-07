<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\Shop;
use App\Services\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        ]);
    }

    /**
     * Store a newly created dining table.
     */
    public function store(Request $request): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');

        $validated = $request->validate([
            'shop_id' => ['required', 'integer', Rule::exists('shops', 'id')->where('tenant_id', $tenant->id)],
            'number_of_tables' => ['required', 'integer', 'min:1', 'max:200'],
            'tables' => ['required', 'array'],
            'tables.*.seating_capacity' => ['required', 'integer', 'min:1', 'max:50'],
            'tables.*.color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'zone' => ['required', 'string', 'max:64'],
            'status' => ['required', 'string', Rule::in(['available', 'occupied', 'reserved', 'cleaning'])],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'number_of_tables.required' => 'Number of tables is required.',
            'number_of_tables.min' => 'Create at least 1 table.',
            'number_of_tables.max' => 'You can create up to 200 tables at a time.',
            'tables.required' => 'Set the seats and color for each table.',
            'tables.*.seating_capacity.required' => 'Enter the seat capacity for each table.',
            'tables.*.color.required' => 'Choose a color for each table.',
            'tables.*.color.regex' => 'Each table color must be a valid hex color.',
        ]);

        $numberOfTables = (int) $validated['number_of_tables'];
        if (count($validated['tables']) !== $numberOfTables) {
            throw ValidationException::withMessages([
                'number_of_tables' => 'Set the seats and color for every table in this batch.',
            ]);
        }

        $createdRange = DB::transaction(function () use ($tenant, $validated, $numberOfTables): array {
            Shop::query()->where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($validated['shop_id']);
            $existingTables = DiningTable::query()
                ->where('tenant_id', $tenant->id)
                ->where('shop_id', $validated['shop_id'])
                ->get(['name', 'code']);
            $existingNumbers = [];
            foreach ($existingTables as $table) {
                foreach ([$table->name => '/^Table\\s+0*(\\d+)$/i', $table->code => '/^T-0*(\\d+)$/i'] as $value => $pattern) {
                    if (preg_match($pattern, $value, $matches)) {
                        $existingNumbers[(int) $matches[1]] = true;
                    }
                }
            }

            $firstNumber = $existingNumbers === [] ? 1 : max(array_keys($existingNumbers)) + 1;
            $lastNumber = $firstNumber + $numberOfTables - 1;
            $tableConfigs = array_values($validated['tables']);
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
                    'seating_capacity' => $tableOptions['seating_capacity'],
                    'color' => strtoupper($tableOptions['color']),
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
