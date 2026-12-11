<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\ConsumptionPolicy;
use App\Http\Controllers\Controller;
use App\Http\Controllers\MpesaCallbackController;
use App\Models\CashierShift;
use App\Models\Category;
use App\Models\DiningTable;
use App\Models\FleetBooking;
use App\Models\FleetCustomer;
use App\Models\FleetPayment;
use App\Models\FleetVehicle;
use App\Models\GarageCustomer;
use App\Models\GarageEstimate;
use App\Models\GarageJobCard;
use App\Models\GaragePayment;
use App\Models\GarageVehicle;
use App\Models\GymCheckin;
use App\Models\GymMember;
use App\Models\GymPayment;
use App\Models\GymPlan;
use App\Models\GymSubscription;
use App\Models\InventoryStock;
use App\Models\MpesaCredential;
use App\Models\MpesaTransaction;
use App\Models\Parcel;
use App\Models\ParcelEvent;
use App\Models\PosHeldOrder;
use App\Models\Product;
use App\Models\PrintJob;
use App\Models\Register;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\UnmatchedMpesaCallback;
use App\Services\AccountingService;
use App\Services\GymCheckinService;
use App\Services\ModuleService;
use App\Services\MpesaStkPushService;
use App\Services\PlatformBillingService;
use App\Services\RecipeService;
use App\Services\SaleService;
use App\Services\TenantContext;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PosController extends Controller
{
    public function __construct(
        private readonly SaleService $saleService,
        private readonly ModuleService $moduleService,
    ) {}

    /**
     * POS checkout screen. Supports industry-specific formatted terminal modes.
     * Requires an open cashier shift.
     */
    public function checkout(Request $request): View|RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403, 'Cashier permission required.');

        $openShift = CashierShift::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->latest()
            ->first();

        if (! $openShift) {
            return redirect()->route('tenant.shifts.index')
                ->with('warning', 'You must open a cashier shift before processing sales.');
        }

        // Available modes for POS terminal strictly scoped to active industry modules
        $availableModes = [];

        if ($this->moduleService->isModuleAccessible($tenant, 'gym')) {
            $availableModes['gym'] = ['label' => 'Gym Front Desk', 'icon' => 'bi-activity'];
        }

        if ($this->moduleService->isModuleAccessible($tenant, 'parcels')) {
            $availableModes['parcels'] = ['label' => 'Parcel Logistics', 'icon' => 'bi-box-seam'];
        }

        if ($this->moduleService->isModuleAccessible($tenant, 'fleet')) {
            $availableModes['fleet'] = ['label' => 'Fleet Dispatch', 'icon' => 'bi-car-front'];
        }

        if ($this->moduleService->isModuleAccessible($tenant, 'garage')) {
            $availableModes['garage'] = ['label' => 'Auto Garage Service', 'icon' => 'bi-tools'];
        }

        if ($this->moduleService->isModuleAccessible($tenant, 'salon')) {
            $availableModes['salon'] = ['label' => 'Salon Services', 'icon' => 'bi-scissors'];
        }

        // Retail checkout mode (standard POS catalog sale)
        // Available for general retail/wholesale/hospitality or tenants with product sales enabled
        if (empty($availableModes) || $this->moduleService->isModuleAccessible($tenant, 'mod-products') || in_array($tenant->industry, ['retail', 'wholesale', 'restaurant', 'hotel', 'pharmacy', 'agrovet', 'printing-branding', 'general'], true)) {
            $availableModes['retail'] = ['label' => 'Retail Checkout', 'icon' => 'bi-cart3'];
        }

        $defaultMode = match ($tenant->industry) {
            'parcel-delivery' => 'parcels',
            'gym-fitness' => 'gym',
            'car-hire-fleet' => 'fleet',
            'auto-garage' => 'garage',
            'salon', 'beauty-salon', 'spa' => 'salon',
            default => array_key_first($availableModes) ?? 'retail',
        };

        if (! array_key_exists($defaultMode, $availableModes)) {
            $defaultMode = array_key_first($availableModes) ?? 'retail';
        }

        $requestedMode = $request->query('mode');
        if ($requestedMode) {
            abort_unless(array_key_exists($requestedMode, $availableModes), 403, "The requested POS mode '{$requestedMode}' is not available for your industry.");
            $mode = $requestedMode;
        } else {
            $mode = $defaultMode;
        }

        $registers = Register::query()->get();
        $tables = DiningTable::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
        $categories = Category::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->when($mode === 'salon', fn ($query) => $query->whereHas('products', fn ($products) => $products
                ->where(fn ($q) => $q->where('unit_of_measure', 'service')->orWhere('item_type', 'service'))
                ->where('track_stock', false)
                ->where('is_active', true)
                ->whereHas('catalogItem', fn ($catalog) => $catalog->where('is_active', true))))
            ->orderBy('name')
            ->get();

        $destinationShops = $mode === 'parcels' ? Shop::where('tenant_id', $tenant->id)->where('is_active', true)->get() : collect();
        $recentParcels = $mode === 'parcels' ? Parcel::where('tenant_id', $tenant->id)->latest()->limit(10)->get() : collect();

        $gymPlans = $mode === 'gym' ? GymPlan::where('tenant_id', $tenant->id)->where('is_active', true)->get() : collect();
        $gymMembers = $mode === 'gym'
            ? GymMember::where('tenant_id', $tenant->id)
                ->with(['subscriptions' => fn ($q) => $q->latest('id')])
                ->latest()
                ->limit(50)
                ->get()
            : collect();
        $recentCheckins = $mode === 'gym' ? GymCheckin::where('tenant_id', $tenant->id)->with('member')->latest('checked_in_at')->limit(10)->get() : collect();

        $availableVehicles = $mode === 'fleet' ? FleetVehicle::where('tenant_id', $tenant->id)->where('status', 'available')->get() : collect();
        $fleetCustomers = $mode === 'fleet' ? FleetCustomer::where('tenant_id', $tenant->id)->latest()->limit(50)->get() : collect();
        $recentBookings = $mode === 'fleet' ? FleetBooking::where('tenant_id', $tenant->id)->with(['vehicle', 'customer'])->latest()->limit(10)->get() : collect();

        $garageVehicles = $mode === 'garage' ? GarageVehicle::where('tenant_id', $tenant->id)->with('customer')->latest()->limit(50)->get() : collect();
        $garageCustomers = $mode === 'garage' ? GarageCustomer::where('tenant_id', $tenant->id)->latest()->limit(50)->get() : collect();
        $recentJobCards = $mode === 'garage' ? GarageJobCard::where('tenant_id', $tenant->id)->with(['vehicle', 'customer', 'estimate'])->latest()->limit(10)->get() : collect();

        return view('tenant.pos.checkout', [
            'tenant' => $tenant,
            'openShift' => $openShift,
            'mode' => $mode,
            'availableModes' => $availableModes,
            'registers' => $registers,
            'tables' => $tables,
            'categories' => $categories,
            'destinationShops' => $destinationShops,
            'recentParcels' => $recentParcels,
            'gymPlans' => $gymPlans,
            'gymMembers' => $gymMembers,
            'recentCheckins' => $recentCheckins,
            'availableVehicles' => $availableVehicles,
            'fleetCustomers' => $fleetCustomers,
            'recentBookings' => $recentBookings,
            'garageVehicles' => $garageVehicles,
            'garageCustomers' => $garageCustomers,
            'recentJobCards' => $recentJobCards,
        ]);
    }

    public function heldOrders(Request $request): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);

        $shift = CashierShift::query()->where('user_id', $request->user()->id)->where('status', 'open')->latest()->firstOrFail();
        $shop = Shop::query()->findOrFail($shift->shop_id);
        abort_unless((int) $shop->tenant_id === (int) $tenant->id && $request->user()->canAccessShop($shop), 403);

        $orders = PosHeldOrder::query()
            ->with('user:id,name')
            ->where('tenant_id', $tenant->id)
            ->where('shop_id', $shop->id)
            ->whereIn('status', ['held', 'payment_pending'])
            ->latest('updated_at')
            ->limit(100)
            ->get();

        return response()->json([
            'orders' => $orders->map(fn (PosHeldOrder $order): array => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'item_count' => count($order->items ?? []),
                'quantity_count' => collect($order->items ?? [])->sum(fn (array $item): float => (float) ($item['quantity'] ?? 0)),
                'table_name' => $order->diningTable?->name,
                'cashier_name' => $order->user?->name,
                'updated_at' => $order->updated_at?->toIso8601String(),
                'status' => $order->status,
                'can_resume' => $order->status === 'held',
            ]),
        ]);
    }

    public function storeHeldOrder(Request $request): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);

        $validated = $request->validate([
            'held_order_id' => ['nullable', 'integer'],
            'shift_id' => ['required', 'integer', 'exists:cashier_shifts,id'],
            'shop_id' => ['required', 'integer', 'exists:shops,id'],
            'register_id' => ['required', 'integer', 'exists:registers,id'],
            'dining_table_id' => ['nullable', 'integer', 'exists:dining_tables,id'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.manual_consumptions' => ['nullable', 'array'],
            'items.*.manual_consumptions.*.product_id' => ['required_with:items.*.manual_consumptions', 'integer', 'exists:products,id'],
            'items.*.manual_consumptions.*.quantity' => ['required_with:items.*.manual_consumptions', 'numeric', 'min:0.0001'],
            'items.*.manual_consumptions.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.batch_id' => ['nullable', 'integer'],
            'items.*.prescription_id' => ['nullable', 'integer'],
            'items.*.pharmacist_user_id' => ['nullable', 'integer'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $shift = CashierShift::query()->findOrFail($validated['shift_id']);
        abort_unless((int) $shift->tenant_id === (int) $tenant->id, 404);
        abort_unless($shift->status === 'open' && (int) $shift->user_id === (int) $request->user()->id, 403);
        $shop = Shop::query()->findOrFail($validated['shop_id']);
        abort_unless((int) $shop->tenant_id === (int) $tenant->id && (int) $shift->shop_id === (int) $shop->id, 403);
        abort_unless($request->user()->canAccessShop($shop), 403);
        $register = Register::query()->findOrFail($validated['register_id']);
        abort_unless((int) $register->shop_id === (int) $shop->id, 422, 'Register does not belong to this shop.');

        if (! empty($validated['dining_table_id'])) {
            $table = DiningTable::query()->findOrFail($validated['dining_table_id']);
            abort_unless((int) $table->tenant_id === (int) $tenant->id && (int) $table->shop_id === (int) $shop->id, 422, 'Dining table does not belong to this shop.');
        }

        $productIds = collect($validated['items'])->pluck('product_id')->unique();
        $products = Product::query()->where('tenant_id', $tenant->id)->whereIn('id', $productIds)->get();
        abort_unless($products->count() === $productIds->count(), 422, 'One or more products do not belong to this business.');

        $items = collect($validated['items'])->map(fn (array $item): array => array_filter([
            'product_id' => (int) $item['product_id'],
            'quantity' => (float) $item['quantity'],
            'batch_id' => isset($item['batch_id']) ? (int) $item['batch_id'] : null,
            'prescription_id' => isset($item['prescription_id']) ? (int) $item['prescription_id'] : null,
            'pharmacist_user_id' => isset($item['pharmacist_user_id']) ? (int) $item['pharmacist_user_id'] : null,
            'discount' => isset($item['discount']) ? (float) $item['discount'] : null,
        ], fn ($value): bool => $value !== null))->values()->all();

        $heldOrder = DB::transaction(function () use ($validated, $tenant, $shop, $register, $shift, $request, $items): PosHeldOrder {
            if (! empty($validated['held_order_id'])) {
                $order = PosHeldOrder::query()->lockForUpdate()->findOrFail($validated['held_order_id']);
                abort_unless((int) $order->tenant_id === (int) $tenant->id && (int) $order->shop_id === (int) $shop->id, 404);
                abort_unless($order->status === 'held', 409, 'This order is no longer uncompleted. Refresh the order list.');
            } else {
                $order = new PosHeldOrder;
                $order->tenant_id = $tenant->id;
                $order->shop_id = $shop->id;
                $order->order_number = 'HOLD-'.$tenant->id.'-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
            }

            $order->register_id = $register->id;
            $order->cashier_shift_id = $shift->id;
            $order->user_id = $request->user()->id;
            $order->dining_table_id = $validated['dining_table_id'] ?? null;
            $order->items = $items;
            $order->notes = $validated['notes'] ?? null;
            $order->status = 'held';
            $order->save();

            return $order;
        });

        return response()->json([
            'success' => true,
            'order_id' => $heldOrder->id,
            'order_number' => $heldOrder->order_number,
        ]);
    }

    public function showHeldOrder(Request $request, PosHeldOrder $heldOrder): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);
        abort_unless((int) $heldOrder->tenant_id === (int) $tenant->id && $heldOrder->status === 'held', 404);
        $shop = Shop::query()->findOrFail($heldOrder->shop_id);
        abort_unless($request->user()->canAccessShop($shop), 403);

        $items = [];
        foreach ($heldOrder->items ?? [] as $savedItem) {
            $product = Product::query()->with('catalogItem.category')->where('tenant_id', $tenant->id)->findOrFail($savedItem['product_id']);
            $stock = InventoryStock::withoutGlobalScopes()
                ->where('tenant_id', $tenant->id)
                ->where('shop_id', $shop->id)
                ->where('product_id', $product->id)
                ->first();
            $catalogItem = $product->catalogItem;

            $availableQty = null;
            if ($product->consumptionPolicyEnum() === ConsumptionPolicy::RECIPE) {
                $availableQty = app(RecipeService::class)->calculateAvailableServings($product, $shop)['available_servings'];
            } elseif ($product->track_stock) {
                $availableQty = max(0, (float) ($stock?->quantity ?? 0) - (float) ($stock?->reserved_quantity ?? 0));
            }

            $items[] = [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'selling_price' => $catalogItem?->selling_price ?? $product->selling_price,
                'tax_rate' => $catalogItem?->tax_rate ?? $product->tax_rate,
                'tax_type' => $catalogItem?->tax_type ?? $product->tax_type,
                'unit_of_measure' => $product->unit_of_measure,
                'item_type' => $product->item_type,
                'consumption_policy' => $product->consumption_policy,
                'track_stock' => (bool) $product->track_stock,
                'available_quantity' => $availableQty,
                'requires_prescription' => (bool) ($product->metadata['requires_prescription'] ?? false),
                'is_controlled_substance' => (bool) ($product->metadata['is_controlled_substance'] ?? false),
                'category_name' => $catalogItem?->category?->name ?? 'General',
                'image_url' => $product->imageUrl(),
                'qty' => (float) $savedItem['quantity'],
                'batch_id' => $savedItem['batch_id'] ?? null,
                'prescription_id' => $savedItem['prescription_id'] ?? null,
                'pharmacist_user_id' => $savedItem['pharmacist_user_id'] ?? null,
                'discount' => $savedItem['discount'] ?? 0,
            ];
        }

        return response()->json([
            'order' => [
                'id' => $heldOrder->id,
                'order_number' => $heldOrder->order_number,
                'register_id' => $heldOrder->register_id,
                'dining_table_id' => $heldOrder->dining_table_id,
                'items' => $items,
            ],
        ]);
    }

    public function cancelHeldOrder(Request $request, PosHeldOrder $heldOrder): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);
        abort_unless((int) $heldOrder->tenant_id === (int) $tenant->id && $heldOrder->status === 'held', 404);
        $shop = Shop::query()->findOrFail($heldOrder->shop_id);
        abort_unless($request->user()->canAccessShop($shop), 403);

        DB::transaction(function () use ($heldOrder): void {
            $order = PosHeldOrder::query()->lockForUpdate()->findOrFail($heldOrder->id);
            abort_unless($order->status === 'held', 409, 'This order is no longer uncompleted.');
            $order->update(['status' => 'cancelled']);
        });

        return response()->json(['success' => true]);
    }

    /**
     * Process a completed sale. Accepts JSON payload from the POS screen.
     */
    public function processSale(Request $request): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        abort_if($idempotencyKey === '' || strlen($idempotencyKey) > 100, 422, 'A valid Idempotency-Key header is required.');

        $validated = $request->validate([
            'held_order_id' => ['nullable', 'integer', 'exists:pos_held_orders,id'],
            'shift_id' => ['required', 'integer', 'exists:cashier_shifts,id'],
            'register_id' => ['nullable', 'integer', 'exists:registers,id'],
            'dining_table_id' => ['nullable', 'integer', 'exists:dining_tables,id'],
            'shop_id' => ['required', 'integer', 'exists:shops,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.manual_consumptions' => ['nullable', 'array'],
            'items.*.manual_consumptions.*.product_id' => ['required_with:items.*.manual_consumptions', 'integer', 'exists:products,id'],
            'items.*.manual_consumptions.*.quantity' => ['required_with:items.*.manual_consumptions', 'numeric', 'min:0.0001'],
            'items.*.manual_consumptions.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.batch_id' => ['nullable', 'integer'],
            'items.*.prescription_id' => ['nullable', 'integer'],
            'items.*.pharmacist_user_id' => ['nullable', 'integer'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.method' => ['required', 'string', 'in:cash,mpesa,card,cheque,credit'],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:100'],
        ]);
        abort_if(collect($validated['items'])->contains(fn ($item) => ! empty($item['pharmacist_user_id']) && (int) $item['pharmacist_user_id'] !== (int) $request->user()->id), 403, 'The dispensing pharmacist must authenticate as the cashier performing this checkout.');

        $shift = CashierShift::query()->findOrFail($validated['shift_id']);
        abort_if((int) $shift->tenant_id !== (int) $tenant->id, 403);
        abort_if($shift->status !== 'open', 422, 'Cashier shift is not open.');
        abort_if((int) $shift->user_id !== $request->user()->id, 403, 'Shift does not belong to you.');

        $shop = Shop::query()->findOrFail($validated['shop_id']);
        abort_if((int) $shop->tenant_id !== (int) $tenant->id, 403, 'Shop does not belong to this business.');

        $register = $validated['register_id']
            ? Register::query()->findOrFail($validated['register_id'])
            : Register::query()->where('shop_id', $shop->id)->firstOrFail();
        abort_unless((int) $register->shop_id === (int) $shop->id, 422, 'Register does not belong to this shop.');
        abort_unless($request->user()->canAccessShop($shop), 403, 'You are not assigned to this shop.');
        $hasDiscount = collect($validated['items'])->contains(fn ($item) => bccomp((string) ($item['discount'] ?? '0.00'), '0.00', 2) > 0);
        abort_if($hasDiscount
            && ! $request->user()->hasPermission('pos.discount.apply')
            && ! $request->user()->hasPermission('pos.sale.discount')
            && ! $request->user()->hasPermission('pos.discount.override'), 403, 'Discount permission required.');
        abort_if(collect($validated['payments'])->contains(fn ($payment) => $payment['method'] === 'credit')
            && ! $request->user()->hasPermission('pos.sale.credit'), 403, 'Credit sale permission required.');

        $createSale = fn (): Sale => $this->saleService->createSale(
            shop: $shop,
            register: $register,
            shift: $shift,
            user: $request->user(),
            items: $validated['items'],
            payments: $validated['payments'],
            diningTableId: $validated['dining_table_id'] ?? null,
            notes: $validated['notes'] ?? null,
            idempotencyKey: $idempotencyKey
        );

        if (! empty($validated['held_order_id'])) {
            $sale = DB::transaction(function () use ($validated, $tenant, $shop, $createSale): Sale {
                $heldOrder = PosHeldOrder::query()->lockForUpdate()->findOrFail($validated['held_order_id']);
                abort_unless((int) $heldOrder->tenant_id === (int) $tenant->id && (int) $heldOrder->shop_id === (int) $shop->id, 404);
                abort_unless($heldOrder->status === 'held', 409, 'This order has already been completed or cancelled.');

                $sale = $createSale();
                $heldOrder->update([
                    'status' => 'completed',
                    'completed_sale_id' => $sale->id,
                    'completed_at' => now(),
                ]);

                return $sale;
            });
        } else {
            $sale = $createSale();
        }

        return response()->json([
            'success' => true,
            'sale_id' => $sale->id,
            'receipt_number' => $sale->receipt_number,
            'total_amount' => $sale->total_amount,
            'grand_total' => $sale->grand_total,
            'change_due' => $sale->change_due,
            'receipt_url' => route('tenant.pos.receipt', $sale),
        ]);
    }

    /**
     * Process parcel intake at the POS counter and balance cashier shift.
     */
    public function processParcelIntake(Request $request): RedirectResponse|JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403, 'Tenant context not established.');
        abort_unless($this->moduleService->isModuleAccessible($tenant, 'parcel-delivery'), 403, 'Parcel logistics module is not enabled for your industry.');
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);

        $openShift = CashierShift::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->latest()
            ->first();
        abort_if(! $openShift, 422, 'Cashier shift is not open.');

        $validated = $request->validate([
            'destination_shop_id' => ['required', 'integer', 'exists:shops,id'],
            'sender_name' => ['required', 'string', 'max:120'],
            'sender_phone' => ['required', 'string', 'max:32'],
            'recipient_name' => ['required', 'string', 'max:120'],
            'recipient_phone' => ['required', 'string', 'max:32'],
            'contents' => ['required', 'string', 'max:255'],
            'weight_kg' => ['nullable', 'numeric', 'min:0.1', 'max:1000'],
            'service_level' => ['required', 'in:standard,express'],
            'fee' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,mpesa,pod'],
        ]);

        $trackingNumber = 'WB-'.now()->format('Ymd').'-'.strtoupper(Str::random(5));

        $parcel = DB::transaction(function () use ($request, $tenant, $openShift, $validated, $trackingNumber): Parcel {
            $mpesaPayment = $validated['payment_method'] === 'mpesa'
                ? $this->consumeModuleMpesaPayment($request, (int) $tenant->id, (int) $openShift->shop_id, 'parcel_intake', (float) $validated['fee'])
                : null;
            $lockedShift = CashierShift::query()->lockForUpdate()->findOrFail($openShift->id);

            $parcel = Parcel::create([
                'tenant_id' => $tenant->id,
                'tracking_number' => $trackingNumber,
                'origin_shop_id' => $lockedShift->shop_id,
                'current_shop_id' => $lockedShift->shop_id,
                'destination_shop_id' => $validated['destination_shop_id'],
                'sender_name' => $validated['sender_name'],
                'sender_phone' => $validated['sender_phone'],
                'recipient_name' => $validated['recipient_name'],
                'recipient_phone' => $validated['recipient_phone'],
                'contents' => $validated['contents'],
                'weight_kg' => $validated['weight_kg'] ?? 1.0,
                'service_level' => $validated['service_level'],
                'fee' => $validated['fee'],
                'status' => 'received',
                'received_by' => $request->user()->id,
                'received_at' => now(),
            ]);

            ParcelEvent::create([
                'tenant_id' => $tenant->id,
                'parcel_id' => $parcel->id,
                'event_type' => 'received_at_origin',
                'from_status' => null,
                'to_status' => 'received',
                'shop_id' => $lockedShift->shop_id,
                'user_id' => $request->user()->id,
                'note' => 'Intake at POS terminal. Payment: '.strtoupper($validated['payment_method']).($mpesaPayment ? ' ('.$mpesaPayment->provider_receipt.')' : ''),
                'occurred_at' => now(),
            ]);

            $feeStr = number_format((float) $validated['fee'], 2, '.', '');
            if ($validated['payment_method'] === 'cash') {
                $lockedShift->cash_sales = bcadd((string) $lockedShift->cash_sales, $feeStr, 2);
                $lockedShift->expected_cash = $lockedShift->calculateExpectedCash();
                $lockedShift->save();
            } elseif ($validated['payment_method'] === 'mpesa') {
                $lockedShift->mpesa_sales = bcadd((string) $lockedShift->mpesa_sales, $feeStr, 2);
                $lockedShift->save();
            }

            if ((float) $parcel->fee > 0) {
                app(AccountingService::class)->recordModuleRevenueJournal(
                    tenant: $tenant,
                    shop: $lockedShift->shop,
                    method: (string) $validated['payment_method'],
                    amount: $feeStr,
                    description: "Parcel Waybill #{$parcel->tracking_number}",
                    referenceType: 'Parcel',
                    referenceId: (string) $parcel->id,
                    user: $request->user(),
                    entryDate: now()->toDateString()
                );
            }

            return $parcel;
        });
        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'tracking_number' => $trackingNumber,
                'parcel_id' => $parcel->id,
                'waybill_url' => route('tenant.pos.waybill', $parcel),
            ]);
        }

        return redirect()->route('tenant.pos.waybill', $parcel)
            ->with('success', "Parcel registered successfully with Waybill #{$trackingNumber}.");
    }

    /**
     * Printable parcel waybill thermal receipt.
     */
    public function waybill(Parcel $parcel): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($this->moduleService->isModuleAccessible($tenant, 'parcel-delivery'), 403, 'Parcel logistics module is not enabled for your industry.');
        abort_if((int) $parcel->tenant_id !== (int) $tenant->id, 403);

        $parcel->load(['originOffice', 'destinationOffice', 'receivedBy']);

        return view('tenant.pos.slips.waybill', [
            'tenant' => $tenant,
            'parcel' => $parcel,
        ]);
    }

    /**
     * Process Gym Front Desk operations (Check-in, Day pass, Membership plan sales).
     */
    public function processGymAction(Request $request): RedirectResponse|JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($this->moduleService->isModuleAccessible($tenant, 'gym'), 403, 'Gym module is not enabled for your industry.');
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);

        $openShift = CashierShift::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->latest()
            ->first();
        abort_if(! $openShift, 422, 'Cashier shift is not open.');

        $actionType = $request->input('action_type', 'checkin');

        if ($actionType === 'checkin') {
            $validated = $request->validate([
                'member_id' => ['required', 'integer', 'exists:gym_members,id'],
            ]);

            $member = GymMember::where('tenant_id', $tenant->id)->findOrFail($validated['member_id']);
            $result = app(GymCheckinService::class)->checkIn(
                (int) $tenant->id,
                (int) $openShift->shop_id,
                $member,
                'manual',
            );

            if (! $result['ok']) {
                return back()
                    ->withInput()
                    ->withErrors(['member_id' => $result['error']])
                    ->with('error', $result['error']);
            }

            return back()->with('success', "Member {$member->name} checked in successfully.");
        }

        if ($actionType === 'day_pass') {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'phone' => ['required', 'string', 'max:32'],
                'amount' => ['required', 'numeric', 'min:0'],
                'payment_method' => ['required', 'in:cash,mpesa,split'],
                'cash_amount' => ['required_if:payment_method,split', 'nullable', 'numeric', 'gt:0'],
            ]);

            $totalAmount = (float) $validated['amount'];
            $this->validateGymSplitAmounts($validated['payment_method'], $totalAmount, $validated['cash_amount'] ?? null);

            [$member, $payment] = DB::transaction(function () use ($request, $tenant, $openShift, $validated, $totalAmount): array {
                $lockedShift = CashierShift::query()->lockForUpdate()->findOrFail($openShift->id);

                $member = GymMember::firstOrCreate(
                    ['tenant_id' => $tenant->id, 'phone' => $validated['phone']],
                    ['name' => $validated['name'], 'shop_id' => $lockedShift->shop_id]
                );

                $plan = GymPlan::where('tenant_id', $tenant->id)->firstOrCreate(
                    ['name' => 'Day Pass'],
                    ['shop_id' => $lockedShift->shop_id, 'billing_cycle' => 'sessions', 'price' => $totalAmount, 'session_credits' => 1]
                );

                $subscription = GymSubscription::create([
                    'tenant_id' => $tenant->id,
                    'shop_id' => $lockedShift->shop_id,
                    'member_id' => $member->id,
                    'plan_id' => $plan->id,
                    'status' => 'active',
                    'start_date' => today(),
                    'end_date' => today(),
                    'session_credits_remaining' => 0,
                ]);

                $payment = $this->recordGymTenderPayments(
                    request: $request,
                    tenantId: (int) $tenant->id,
                    lockedShift: $lockedShift,
                    subscriptionId: (int) $subscription->id,
                    memberId: (int) $member->id,
                    operation: 'gym_day_pass',
                    method: $validated['payment_method'],
                    totalAmount: $totalAmount,
                    cashAmountInput: isset($validated['cash_amount']) ? (float) $validated['cash_amount'] : null,
                    referencePrefix: 'PASS',
                    note: 'Walk-in Day Pass at POS Terminal',
                );

                GymCheckin::create([
                    'tenant_id' => $tenant->id,
                    'shop_id' => $lockedShift->shop_id,
                    'member_id' => $member->id,
                    'checked_in_at' => now(),
                    'method' => 'manual',
                ]);

                return [$member, $payment];
            });

            return redirect()->route('tenant.pos.gym-slip', $payment)
                ->with('success', "Day Pass issued for {$member->name}.");
        }

        // Plan Sale
        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'exists:gym_members,id'],
            'plan_id' => ['required', 'integer', 'exists:gym_plans,id'],
            'payment_method' => ['required', 'in:cash,mpesa,split'],
            'cash_amount' => ['required_if:payment_method,split', 'nullable', 'numeric', 'gt:0'],
        ]);

        $member = GymMember::where('tenant_id', $tenant->id)->findOrFail($validated['member_id']);
        $plan = GymPlan::where('tenant_id', $tenant->id)->findOrFail($validated['plan_id']);
        $totalAmount = (float) $plan->price;
        $this->validateGymSplitAmounts($validated['payment_method'], $totalAmount, $validated['cash_amount'] ?? null);

        $payment = DB::transaction(function () use ($request, $tenant, $openShift, $validated, $member, $plan, $totalAmount): GymPayment {
            $lockedShift = CashierShift::query()->lockForUpdate()->findOrFail($openShift->id);

            $durationDays = match ($plan->billing_cycle) {
                'weekly' => 7,
                'sessions' => 90,
                default => 30,
            };

            $subscription = GymSubscription::create([
                'tenant_id' => $tenant->id,
                'shop_id' => $lockedShift->shop_id,
                'member_id' => $member->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'start_date' => today(),
                'end_date' => today()->addDays($durationDays),
                'session_credits_remaining' => $plan->session_credits,
            ]);

            return $this->recordGymTenderPayments(
                request: $request,
                tenantId: (int) $tenant->id,
                lockedShift: $lockedShift,
                subscriptionId: (int) $subscription->id,
                memberId: (int) $member->id,
                operation: 'gym_plan_sale',
                method: $validated['payment_method'],
                totalAmount: $totalAmount,
                cashAmountInput: isset($validated['cash_amount']) ? (float) $validated['cash_amount'] : null,
                referencePrefix: 'SUB',
                note: "Membership Plan '{$plan->name}' enrolled via POS",
            );
        });

        return redirect()->route('tenant.pos.gym-slip', $payment)
            ->with('success', "Membership plan {$plan->name} sold to {$member->name}.");
    }

    /**
     * Printable Gym admission / day pass receipt slip.
     */
    public function gymSlip(GymPayment $payment): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($this->moduleService->isModuleAccessible($tenant, 'gym'), 403, 'Gym module is not enabled for your industry.');
        abort_if((int) $payment->tenant_id !== (int) $tenant->id, 403);

        $payment->load(['member', 'subscription.plan']);

        return view('tenant.pos.slips.gym', [
            'tenant' => $tenant,
            'payment' => $payment,
        ]);
    }

    /**
     * Process vehicle dispatch & deposit intake for Fleet Car Hire.
     */
    public function processFleetDispatch(Request $request): RedirectResponse|JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($this->moduleService->isModuleAccessible($tenant, 'fleet'), 403, 'Fleet module is not enabled for your industry.');
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);

        $openShift = CashierShift::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->latest()
            ->first();
        abort_if(! $openShift, 422, 'Cashier shift is not open.');

        $validated = $request->validate([
            'vehicle_id' => ['required', 'integer', 'exists:fleet_vehicles,id'],
            'customer_name' => ['required', 'string', 'max:120'],
            'customer_phone' => ['required', 'string', 'max:32'],
            'id_number' => ['nullable', 'string', 'max:32'],
            'license_number' => ['nullable', 'string', 'max:32'],
            'pickup_at' => ['required', 'date'],
            'return_at' => ['required', 'date', 'after:pickup_at'],
            'agreed_rate' => ['required', 'numeric', 'min:0'],
            'deposit_amount' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['required', 'in:cash,mpesa'],
        ]);

        $vehicle = FleetVehicle::where('tenant_id', $tenant->id)->findOrFail($validated['vehicle_id']);
        abort_if($vehicle->status !== 'available', 422, 'Selected vehicle is not available.');
        abort_if($validated['payment_method'] === 'mpesa' && (float) $validated['deposit_amount'] <= 0, 422, 'Enter a deposit greater than zero to collect by M-Pesa.');

        [$booking, $customer] = DB::transaction(function () use ($request, $tenant, $openShift, $validated, $vehicle): array {
            $lockedVehicle = FleetVehicle::where('tenant_id', $tenant->id)->lockForUpdate()->findOrFail($vehicle->id);
            abort_if($lockedVehicle->status !== 'available', 422, 'Selected vehicle is not available.');
            $mpesaPayment = (float) $validated['deposit_amount'] > 0 && $validated['payment_method'] === 'mpesa'
                ? $this->consumeModuleMpesaPayment($request, (int) $tenant->id, (int) $openShift->shop_id, 'fleet_dispatch', (float) $validated['deposit_amount'])
                : null;
            $lockedShift = CashierShift::query()->lockForUpdate()->findOrFail($openShift->id);

            $customer = FleetCustomer::firstOrCreate(
                ['tenant_id' => $tenant->id, 'phone' => $validated['customer_phone']],
                [
                    'name' => $validated['customer_name'],
                    'shop_id' => $lockedShift->shop_id,
                    'id_number' => $validated['id_number'] ?? null,
                    'license_number' => $validated['license_number'] ?? null,
                ]
            );

            $pickup = Carbon::parse($validated['pickup_at']);
            $return = Carbon::parse($validated['return_at']);
            $days = max(1, $pickup->diffInDays($return) ?: 1);
            $totalRental = (float) $validated['agreed_rate'] * $days;
            $totalBilled = $totalRental + (float) $validated['deposit_amount'];

            $booking = FleetBooking::create([
                'tenant_id' => $tenant->id,
                'shop_id' => $lockedShift->shop_id,
                'vehicle_id' => $lockedVehicle->id,
                'customer_id' => $customer->id,
                'pickup_at' => $validated['pickup_at'],
                'return_at' => $validated['return_at'],
                'rate_type' => 'daily',
                'agreed_rate' => $validated['agreed_rate'],
                'deposit_amount' => $validated['deposit_amount'],
                'deposit_paid' => true,
                'total_billed' => $totalBilled,
                'status' => 'active',
            ]);

            $lockedVehicle->update(['status' => 'booked']);

            $fp = FleetPayment::create([
                'booking_id' => $booking->id,
                'tenant_id' => $tenant->id,
                'shop_id' => $lockedShift->shop_id,
                'type' => 'deposit',
                'amount' => $validated['deposit_amount'],
                'method' => $validated['payment_method'],
                'reference' => $mpesaPayment?->provider_receipt ?? 'DEP-'.strtoupper(Str::random(6)),
                'paid_at' => now(),
            ]);

            $depositStr = number_format((float) $validated['deposit_amount'], 2, '.', '');
            if ($validated['payment_method'] === 'cash') {
                $lockedShift->cash_sales = bcadd((string) $lockedShift->cash_sales, $depositStr, 2);
                $lockedShift->expected_cash = $lockedShift->calculateExpectedCash();
                $lockedShift->save();
            } else {
                $lockedShift->mpesa_sales = bcadd((string) $lockedShift->mpesa_sales, $depositStr, 2);
                $lockedShift->save();
            }

            app(AccountingService::class)->recordModuleRevenueJournal(
                tenant: $tenant,
                shop: $lockedShift->shop,
                method: (string) $validated['payment_method'],
                amount: $depositStr,
                description: 'Fleet Booking Payment #'.$fp->reference,
                referenceType: 'FleetPayment',
                referenceId: (string) $fp->id,
                user: $request->user(),
                entryDate: now()->toDateString()
            );

            return [$booking, $customer];
        });

        return redirect()->route('tenant.pos.fleet-slip', $booking)
            ->with('success', "Vehicle {$vehicle->plate} dispatched to {$customer->name}.");
    }

    /**
     * Printable Fleet Gate Pass & Handover Agreement slip.
     */
    public function fleetSlip(FleetBooking $booking): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($this->moduleService->isModuleAccessible($tenant, 'fleet'), 403, 'Fleet module is not enabled for your industry.');
        abort_if((int) $booking->tenant_id !== (int) $tenant->id, 403);

        $booking->load(['vehicle', 'customer', 'payments']);

        return view('tenant.pos.slips.fleet', [
            'tenant' => $tenant,
            'booking' => $booking,
        ]);
    }

    /**
     * Process vehicle intake and service counter job card creation for Auto Garage.
     */
    public function processGarageIntake(Request $request): RedirectResponse|JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($this->moduleService->isModuleAccessible($tenant, 'garage'), 403, 'Auto garage module is not enabled for your industry.');
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);

        $openShift = CashierShift::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->latest()
            ->first();
        abort_if(! $openShift, 422, 'Cashier shift is not open.');

        $validated = $request->validate([
            'plate' => ['required', 'string', 'max:20'],
            'make' => ['required', 'string', 'max:60'],
            'model' => ['required', 'string', 'max:60'],
            'customer_name' => ['required', 'string', 'max:120'],
            'customer_phone' => ['required', 'string', 'max:32'],
            'mileage_in' => ['nullable', 'integer', 'min:0'],
            'service_notes' => ['required', 'string', 'max:500'],
            'labour_estimate' => ['required', 'numeric', 'min:0'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,mpesa'],
        ]);

        $depositAmount = (float) ($validated['deposit_amount'] ?? 0);
        abort_if(($validated['payment_method'] ?? null) === 'mpesa' && $depositAmount <= 0, 422, 'Enter a deposit greater than zero to collect by M-Pesa.');

        $jobNumber = 'JC-'.now()->format('Ymd').'-'.strtoupper(Str::random(4));
        [$jobCard, $vehicle] = DB::transaction(function () use ($request, $tenant, $openShift, $validated, $depositAmount, $jobNumber): array {
            $mpesaPayment = $depositAmount > 0 && ($validated['payment_method'] ?? null) === 'mpesa'
                ? $this->consumeModuleMpesaPayment($request, (int) $tenant->id, (int) $openShift->shop_id, 'garage_intake', $depositAmount)
                : null;
            $lockedShift = CashierShift::query()->lockForUpdate()->findOrFail($openShift->id);

            $customer = GarageCustomer::firstOrCreate(
                ['tenant_id' => $tenant->id, 'phone' => $validated['customer_phone']],
                ['name' => $validated['customer_name'], 'shop_id' => $lockedShift->shop_id]
            );

            $vehicle = GarageVehicle::firstOrCreate(
                ['tenant_id' => $tenant->id, 'plate' => strtoupper(trim($validated['plate']))],
                [
                    'customer_id' => $customer->id,
                    'shop_id' => $lockedShift->shop_id,
                    'make' => $validated['make'],
                    'model' => $validated['model'],
                ]
            );

            $jobCard = GarageJobCard::create([
                'tenant_id' => $tenant->id,
                'shop_id' => $lockedShift->shop_id,
                'vehicle_id' => $vehicle->id,
                'customer_id' => $customer->id,
                'job_number' => $jobNumber,
                'status' => 'received',
                'mileage_in' => $validated['mileage_in'] ?? null,
                'notes' => $validated['service_notes'],
                'received_at' => now(),
            ]);

            $estimate = GarageEstimate::create([
                'tenant_id' => $tenant->id,
                'shop_id' => $lockedShift->shop_id,
                'job_id' => $jobCard->id,
                'total_labour' => $validated['labour_estimate'],
                'total_parts' => 0,
                'grand_total' => $validated['labour_estimate'],
                'notes' => 'Initial estimate at POS counter',
            ]);

            $jobCard->update(['estimate_id' => $estimate->id]);

            if ($depositAmount > 0 && ! empty($validated['payment_method'])) {
                $grp = GaragePayment::create([
                    'tenant_id' => $tenant->id,
                    'shop_id' => $lockedShift->shop_id,
                    'job_id' => $jobCard->id,
                    'amount' => $depositAmount,
                    'method' => $validated['payment_method'],
                    'reference' => $mpesaPayment?->provider_receipt ?? 'GAR-'.strtoupper(Str::random(6)),
                    'paid_at' => now(),
                    'notes' => 'Intake deposit at POS',
                ]);

                $depositStr = number_format($depositAmount, 2, '.', '');
                if ($validated['payment_method'] === 'cash') {
                    $lockedShift->cash_sales = bcadd((string) $lockedShift->cash_sales, $depositStr, 2);
                    $lockedShift->expected_cash = $lockedShift->calculateExpectedCash();
                    $lockedShift->save();
                } else {
                    $lockedShift->mpesa_sales = bcadd((string) $lockedShift->mpesa_sales, $depositStr, 2);
                    $lockedShift->save();
                }

                app(AccountingService::class)->recordModuleRevenueJournal(
                    tenant: $tenant,
                    shop: $lockedShift->shop,
                    method: (string) $validated['payment_method'],
                    amount: $depositStr,
                    description: 'Garage Job Payment #'.$grp->reference,
                    referenceType: 'GaragePayment',
                    referenceId: (string) $grp->id,
                    user: $request->user(),
                    entryDate: now()->toDateString()
                );
            }

            return [$jobCard, $vehicle];
        });

        return redirect()->route('tenant.pos.garage-slip', $jobCard)
            ->with('success', "Job card #{$jobNumber} created for vehicle {$vehicle->plate}.");
    }

    /**
     * Printable Auto Garage Job Card Work Order slip.
     */
    public function garageSlip(GarageJobCard $jobCard): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($this->moduleService->isModuleAccessible($tenant, 'garage'), 403, 'Auto garage module is not enabled for your industry.');
        abort_if((int) $jobCard->tenant_id !== (int) $tenant->id, 403);

        $jobCard->load(['vehicle', 'customer', 'estimate', 'payments']);

        return view('tenant.pos.slips.garage', [
            'tenant' => $tenant,
            'jobCard' => $jobCard,
        ]);
    }

    /**
     * Trigger M-Pesa STK Push from the checkout screen.
     */
    public function initiateMpesaStkPush(Request $request, MpesaStkPushService $stkPush): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        abort_if($idempotencyKey === '' || strlen($idempotencyKey) > 100, 422, 'A valid Idempotency-Key header is required.');

        $validated = $request->validate([
            'held_order_id' => ['nullable', 'integer', 'exists:pos_held_orders,id'],
            'sale_id' => ['nullable', 'integer', 'exists:sales,id'],
            'shift_id' => ['required', 'integer', 'exists:cashier_shifts,id'],
            'shop_id' => ['required', 'integer', 'exists:shops,id'],
            'register_id' => ['required', 'integer', 'exists:registers,id'],
            'dining_table_id' => ['nullable', 'integer', 'exists:dining_tables,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.manual_consumptions' => ['nullable', 'array'],
            'items.*.manual_consumptions.*.product_id' => ['required_with:items.*.manual_consumptions', 'integer', 'exists:products,id'],
            'items.*.manual_consumptions.*.quantity' => ['required_with:items.*.manual_consumptions', 'numeric', 'min:0.0001'],
            'items.*.manual_consumptions.*.unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'items.*.batch_id' => ['nullable', 'integer'],
            'items.*.prescription_id' => ['nullable', 'integer'],
            'items.*.pharmacist_user_id' => ['nullable', 'integer'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'cash_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0'],
            'phone_number' => ['required', 'string', 'min:9', 'max:20'],
        ]);
        abort_if(collect($validated['items'])->contains(fn ($item) => ! empty($item['pharmacist_user_id']) && (int) $item['pharmacist_user_id'] !== (int) $request->user()->id), 403, 'The dispensing pharmacist must authenticate as the cashier performing this checkout.');

        $shift = CashierShift::query()->findOrFail($validated['shift_id']);
        abort_unless((int) $shift->tenant_id === (int) $tenant->id
            && (int) $shift->user_id === (int) $request->user()->id
            && $shift->status === 'open', 403, 'An open cashier shift assigned to you is required.');
        $shop = Shop::query()->findOrFail($validated['shop_id']);
        abort_unless((int) $shop->tenant_id === (int) $tenant->id && $request->user()->canAccessShop($shop), 403, 'Shop does not belong to this business or is not assigned to you.');
        abort_unless((int) $shift->shop_id === (int) $shop->id, 422, 'Cashier shift belongs to another shop.');
        $register = Register::query()->findOrFail($validated['register_id']);
        abort_unless((int) $register->shop_id === (int) $shop->id, 422, 'Register does not belong to this shop.');

        $heldOrder = null;
        $sale = DB::transaction(function () use ($tenant, $shop, $register, $request, $validated, $shift, $idempotencyKey, &$heldOrder): Sale {
            if (! empty($validated['held_order_id'])) {
                $heldOrder = PosHeldOrder::query()->lockForUpdate()->findOrFail($validated['held_order_id']);
                abort_unless((int) $heldOrder->tenant_id === (int) $tenant->id && (int) $heldOrder->shop_id === (int) $shop->id, 404);
                abort_unless(in_array($heldOrder->status, ['held', 'payment_pending'], true), 409, 'This order is already linked to a payment attempt or has been completed.');
            }

            $pendingSale = $this->saleService->createPendingMpesaSale(
                shop: $shop,
                register: $register,
                user: $request->user(),
                items: $validated['items'],
                shift: $shift,
                notes: $validated['notes'] ?? null,
                diningTableId: $validated['dining_table_id'] ?? null,
                idempotencyKey: $idempotencyKey,
                cashAmount: number_format((float) ($validated['cash_amount'] ?? 0), 2, '.', ''),
                saleId: isset($validated['sale_id']) ? (int) $validated['sale_id'] : ($heldOrder?->pending_sale_id ? (int) $heldOrder->pending_sale_id : null),
            );
            if ($heldOrder) {
                $alreadyLinkedToThisSale = $heldOrder->status === 'payment_pending'
                    && (int) $heldOrder->pending_sale_id === (int) $pendingSale->id;
                abort_unless($heldOrder->status === 'held' || $alreadyLinkedToThisSale, 409, 'This order has already been linked to a payment attempt.');
                if ($heldOrder->status === 'held') {
                    $heldOrder->update(['status' => 'payment_pending', 'pending_sale_id' => $pendingSale->id]);
                }
            }

            return $pendingSale;
        });
        $mpesaAmount = collect(data_get($sale->pending_checkout_data, 'payments', []))
            ->firstWhere('method', 'mpesa')['amount'] ?? null;
        abort_unless(is_numeric($mpesaAmount) && (float) $mpesaAmount > 0, 409, 'The pending checkout has no valid M-Pesa balance.');

        try {
            $result = $stkPush->initiate(
                tenantId: $tenant->id,
                branchId: $shop->id,
                phoneNumber: $validated['phone_number'],
                amount: (float) $mpesaAmount,
                accountReference: $sale->sale_number,
                description: 'POS Sale',
                saleId: $sale->id,
                idempotencyKey: $idempotencyKey,
            );
        } catch (\Throwable $exception) {
            $hasBlockingAttempt = MpesaTransaction::query()->where('sale_id', $sale->id)
                ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)->exists();
            if (! $hasBlockingAttempt) {
                $this->saleService->releasePendingMpesaStock($sale);
                $this->restoreHeldOrderAfterFailedPayment($heldOrder);
            }
            if ($hasBlockingAttempt) {
                return response()->json(['success' => false, 'status' => 'unknown', 'customer_message' => 'An M-Pesa attempt is still being checked. Do not retry yet.'], 409);
            }

            return response()->json(['success' => false, 'customer_message' => 'M-Pesa request could not be started. You may retry this checkout.'], 422);
        }

        if ($result['status'] === 'failed') {
            $hasBlockingAttempt = MpesaTransaction::query()->where('sale_id', $sale->id)
                ->whereIn('status', MpesaTransaction::RETRY_BLOCKING_STATUSES)->exists();
            if (! $hasBlockingAttempt) {
                $this->saleService->releasePendingMpesaStock($sale);
                $this->restoreHeldOrderAfterFailedPayment($heldOrder);
            }
        }

        $httpStatus = match ($result['status']) {
            'confirmed' => 200,
            'initiated', 'unknown' => 202,
            default => 422,
        };

        return response()->json($result + [
            'success' => in_array($result['status'], ['initiated', 'confirmed'], true),
            'sale_id' => $sale->id,
            'total_amount' => $sale->grand_total,
            'mpesa_amount' => $mpesaAmount,
        ], $httpStatus);
    }

    private function restoreHeldOrderAfterFailedPayment(?PosHeldOrder $heldOrder): void
    {
        if (! $heldOrder) {
            return;
        }

        PosHeldOrder::query()->whereKey($heldOrder->id)->where('status', 'payment_pending')->update([
            'status' => 'held',
            'pending_sale_id' => null,
        ]);
    }

    public function mpesaStkStatus(Request $request, MpesaTransaction $transaction): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless((int) $transaction->tenant_id === (int) $tenant->id, 404);

        return response()->json($this->serializeMpesaStatus($transaction, $request->user()));
    }

    /**
     * Actively fetch/query Safaricom STK status or match an arriving callback / manual receipt code.
     */
    public function fetchMpesaPayment(
        Request $request,
        MpesaStkPushService $stkPush,
        PlatformBillingService $billing
    ): JsonResponse {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('pos.sale.create'), 403);

        $validated = $request->validate([
            'transaction_id' => ['nullable', 'integer'],
            'sale_id' => ['nullable', 'integer'],
            'operation' => ['nullable', 'string', 'max:64'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'reference' => ['nullable', 'string', 'max:64'],
        ]);

        $openShift = CashierShift::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->latest()
            ->first();
        abort_if(! $openShift, 422, 'Cashier shift is not open.');
        abort_unless($request->user()->canAccessShop((int) $openShift->shop_id), 403, 'You are not assigned to this shop.');

        $transactionId = isset($validated['transaction_id']) ? (int) $validated['transaction_id'] : 0;
        $reference = strtoupper(trim((string) ($validated['reference'] ?? '')));

        abort_if($transactionId < 1 && $reference === '', 422, 'Send an STK Push first or enter a customer M-Pesa receipt reference to fetch.');

        $transaction = null;
        if ($transactionId > 0) {
            $transaction = MpesaTransaction::query()
                ->where('tenant_id', $tenant->id)
                ->where('shop_id', $openShift->shop_id)
                ->findOrFail($transactionId);
        } elseif ($reference !== '') {
            $receiptHash = hash('sha256', $reference);
            $matched = MpesaTransaction::query()
                ->where('tenant_id', $tenant->id)
                ->where('shop_id', $openShift->shop_id)
                ->where('receipt_hash', $receiptHash)
                ->first();

            if (! $matched) {
                $this->replayPendingCallbacksForReceipt((int) $tenant->id, $reference, $billing);
                $matched = MpesaTransaction::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('shop_id', $openShift->shop_id)
                    ->where('receipt_hash', $receiptHash)
                    ->first();
            }

            if (! $matched) {
                return response()->json([
                    'success' => false,
                    'found' => false,
                    'transaction_status' => null,
                    'retry_allowed' => true,
                    'message' => "No verified M-Pesa payment found yet for receipt '{$reference}'. Wait for M-Pesa confirmation or resend the STK prompt.",
                ]);
            }

            if ($matched->status === MpesaTransaction::STATUS_CONFIRMED) {
                if (! empty($validated['operation'])) {
                    if ($matched->operation_completed_at !== null) {
                        return response()->json([
                            'success' => false,
                            'found' => true,
                            'transaction_status' => $matched->status,
                            'message' => "M-Pesa receipt '{$reference}' has already been applied to a completed order.",
                        ], 409);
                    }
                    if ($matched->operation_type !== $validated['operation']) {
                        return response()->json([
                            'success' => false,
                            'found' => true,
                            'transaction_status' => $matched->status,
                            'message' => "M-Pesa receipt '{$reference}' belongs to a different operation type.",
                        ], 409);
                    }
                    if (isset($validated['amount']) && bccomp((string) $matched->amount, number_format(ceil((float) $validated['amount']), 2, '.', ''), 2) !== 0) {
                        return response()->json([
                            'success' => false,
                            'found' => true,
                            'transaction_status' => $matched->status,
                            'message' => "M-Pesa receipt '{$reference}' amount (KES {$matched->amount}) does not match the checkout amount.",
                        ], 409);
                    }
                } elseif (! empty($validated['sale_id']) && (int) $matched->sale_id !== (int) $validated['sale_id']) {
                    return response()->json([
                        'success' => false,
                        'found' => true,
                        'transaction_status' => $matched->status,
                        'message' => "M-Pesa receipt '{$reference}' belongs to another sale.",
                    ], 409);
                }
            }

            $transaction = $matched;
        }

        // First replay any matching pending unmatched callbacks for this transaction before hitting Daraja Query
        if ($transaction->checkout_request_id && in_array($transaction->status, [
            MpesaTransaction::STATUS_PENDING,
            MpesaTransaction::STATUS_UNKNOWN,
            MpesaTransaction::STATUS_TIMED_OUT,
            MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT,
        ], true)) {
            $this->replayPendingCallbacksForTransaction($transaction, $billing);
            $transaction->refresh();
        }

        $queryMessage = null;
        if (in_array($transaction->status, [
            MpesaTransaction::STATUS_PENDING,
            MpesaTransaction::STATUS_UNKNOWN,
            MpesaTransaction::STATUS_TIMED_OUT,
        ], true)) {
            $queryMessage = $stkPush->reconcileLiveStatus($transaction, $this->saleService);
            $transaction->refresh();
            if ($transaction->status === MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT) {
                $this->replayPendingCallbacksForTransaction($transaction, $billing);
                $transaction->refresh();
                if ($transaction->status === MpesaTransaction::STATUS_CONFIRMED) {
                    $queryMessage = "Payment confirmed! M-Pesa Ref: {$transaction->provider_receipt}.";
                }
            }
        }

        $payload = $this->serializeMpesaStatus($transaction, $request->user());
        $payload['success'] = $transaction->status === MpesaTransaction::STATUS_CONFIRMED;
        $payload['found'] = true;
        $payload['message'] = $queryMessage ?? match ($transaction->status) {
            MpesaTransaction::STATUS_CONFIRMED => 'Payment confirmed'.($transaction->provider_receipt ? " (M-Pesa Ref: {$transaction->provider_receipt})" : '').'.',
            MpesaTransaction::STATUS_FAILED => 'Payment failed'.($transaction->result_description ? ": {$transaction->result_description}" : '').'. Click Resend STK Prompt to try again.',
            MpesaTransaction::STATUS_SUCCEEDED_PENDING_RECEIPT => 'Safaricom confirms payment succeeded; awaiting receipt callback. Do not resend.',
            MpesaTransaction::STATUS_MANUAL_REVIEW => 'This payment is flagged for manual review. Do not resend.',
            MpesaTransaction::STATUS_REFUND_REQUIRED => 'This payment arrived too late and is flagged for refund review.',
            default => 'Still awaiting M-Pesa confirmation from the customer phone.',
        };

        return response()->json($payload);
    }

    /** @return array<string, mixed> */
    private function serializeMpesaStatus(MpesaTransaction $transaction, mixed $user): array
    {
        if ($transaction->sale_id === null && $transaction->operation_type !== null) {
            abort_unless($transaction->shop_id && $user->canAccessShop((int) $transaction->shop_id), 403);

            return [
                'transaction_id' => $transaction->id,
                'transaction_status' => $transaction->status,
                'provider_receipt' => $transaction->provider_receipt,
                'result_description' => $transaction->result_description,
                'retry_allowed' => $transaction->status === MpesaTransaction::STATUS_FAILED,
                'sale_status' => null,
                'receipt_url' => null,
                'operation_type' => $transaction->operation_type,
            ];
        }

        abort_unless($transaction->sale_id, 404);
        $sale = Sale::withoutGlobalScopes()->findOrFail($transaction->sale_id);
        abort_unless((int) $sale->user_id === (int) $user->id || $user->hasPermission('pos.sales.view'), 403);

        return [
            'transaction_id' => $transaction->id,
            'transaction_status' => $transaction->status,
            'provider_receipt' => $transaction->provider_receipt,
            'sale_status' => $sale->status,
            'receipt_url' => $sale->status === 'completed' ? route('tenant.pos.receipt', $sale) : null,
            'retry_allowed' => $transaction->status === MpesaTransaction::STATUS_FAILED,
            'result_description' => $transaction->result_description,
        ];
    }

    private function replayPendingCallbacksForTransaction(MpesaTransaction $transaction, PlatformBillingService $billing): void
    {
        $candidates = UnmatchedMpesaCallback::query()
            ->where('mpesa_credential_id', $transaction->mpesa_credential_id)
            ->where('processing_status', 'pending')
            ->whereNotNull('payload_ciphertext')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        foreach ($candidates as $callback) {
            try {
                $rawPayload = Crypt::decryptString((string) $callback->payload_ciphertext);
                $decoded = json_decode($rawPayload, true);
                $stkCallback = $decoded['Body']['stkCallback'] ?? null;
                if (! is_array($stkCallback)) {
                    continue;
                }
                if ((string) ($stkCallback['CheckoutRequestID'] ?? '') !== (string) $transaction->checkout_request_id) {
                    continue;
                }

                $this->replayCallbackRecord($callback, $rawPayload, $billing);
                break;
            } catch (\Throwable) {
                continue;
            }
        }
    }

    private function replayPendingCallbacksForReceipt(int $tenantId, string $receipt, PlatformBillingService $billing): void
    {
        $credentialIds = MpesaCredential::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->pluck('id');
        if ($credentialIds->isEmpty()) {
            return;
        }

        $candidates = UnmatchedMpesaCallback::query()
            ->whereIn('mpesa_credential_id', $credentialIds)
            ->where('processing_status', 'pending')
            ->whereNotNull('payload_ciphertext')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        foreach ($candidates as $callback) {
            try {
                $rawPayload = Crypt::decryptString((string) $callback->payload_ciphertext);
                $decoded = json_decode($rawPayload, true);
                $items = $decoded['Body']['stkCallback']['CallbackMetadata']['Item'] ?? [];
                $cbReceipt = '';
                foreach (is_array($items) ? $items : [] as $item) {
                    if (($item['Name'] ?? null) === 'MpesaReceiptNumber') {
                        $cbReceipt = strtoupper(trim((string) ($item['Value'] ?? '')));
                    }
                }
                if ($cbReceipt !== $receipt) {
                    continue;
                }

                $this->replayCallbackRecord($callback, $rawPayload, $billing);
                break;
            } catch (\Throwable) {
                continue;
            }
        }
    }

    private function replayCallbackRecord(UnmatchedMpesaCallback $callback, string $rawPayload, PlatformBillingService $billing): void
    {
        $credential = MpesaCredential::withoutGlobalScopes()->find($callback->mpesa_credential_id);
        if (! $credential) {
            return;
        }

        $replayRequest = Request::create(
            '/api/mpesa/callback/'.$credential->callback_token,
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            $rawPayload,
        );
        $response = app(MpesaCallbackController::class)->handle($replayRequest, $credential->callback_token, $billing, $this->saleService, internalReplay: true);
        $data = $response->getData(true);
        $settled = $response->isSuccessful() && (string) ($data['ResultCode'] ?? '') === '0';
        UnmatchedMpesaCallback::query()->whereKey($callback->id)->update([
            'processing_status' => $settled ? 'processed' : 'pending',
            'processed_at' => $settled ? now() : null,
        ]);
    }

    /** Start an STK request for an industry-specific POS operation. */
    public function initiateModuleMpesaStkPush(Request $request, MpesaStkPushService $stkPush): JsonResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);

        $validated = $request->validate([
            'operation' => ['required', 'string', 'in:gym_day_pass,gym_plan_sale,parcel_intake,fleet_dispatch,garage_intake'],
            'phone_number' => ['required', 'string', 'min:9', 'max:20'],
            'payload' => ['required', 'array'],
        ]);
        $operation = $validated['operation'];
        $module = match ($operation) {
            'gym_day_pass', 'gym_plan_sale' => 'gym',
            'parcel_intake' => 'parcel-delivery',
            'fleet_dispatch' => 'fleet',
            'garage_intake' => 'garage',
        };
        abort_unless($this->moduleService->isModuleAccessible($tenant, $module), 403, 'This payment workflow is not enabled for your business.');

        $shift = CashierShift::query()
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->latest()
            ->first();
        abort_if(! $shift, 422, 'Cashier shift is not open.');
        abort_unless($request->user()->canAccessShop($shift->shop_id), 403, 'You are not assigned to this shop.');

        $payload = $this->normalizePaymentPayload($validated['payload']);
        $paymentMethod = $payload['payment_method'] ?? null;
        $supportsSplit = in_array($operation, ['gym_day_pass', 'gym_plan_sale'], true);
        abort_unless(
            $paymentMethod === 'mpesa' || ($supportsSplit && $paymentMethod === 'split'),
            422,
            'Choose M-Pesa or Split (Cash + M-Pesa) before requesting a prompt.'
        );
        $amount = $this->modulePaymentAmount($operation, $payload, (int) $tenant->id);
        abort_if($amount <= 0, 422, 'The M-Pesa payment amount must be greater than zero.');
        abort_if(abs($amount - ceil($amount)) > 0.00001, 422, 'M-Pesa STK payments must be a whole number of shillings.');

        $fingerprint = $this->paymentPayloadFingerprint($payload);
        try {
            $result = $stkPush->initiate(
                tenantId: $tenant->id,
                branchId: $shift->shop_id,
                phoneNumber: $validated['phone_number'],
                amount: $amount,
                accountReference: strtoupper(substr($operation, 0, 6)).'-'.strtoupper(substr($fingerprint, 0, 5)),
                description: 'POS payment',
                operationType: $operation,
                operationFingerprint: $fingerprint,
                idempotencyKey: trim((string) ($request->header('Idempotency-Key') ?: 'operation-'.$fingerprint)),
            );
        } catch (\Throwable $exception) {
            return response()->json([
                'success' => false,
                'customer_message' => 'M-Pesa request could not be started. Check the tenant or branch credential and try again.',
            ], 422);
        }

        $httpStatus = match ($result['status']) {
            'confirmed' => 200,
            'initiated', 'unknown' => 202,
            default => 422,
        };

        return response()->json([
            'success' => in_array($result['status'], ['initiated', 'confirmed'], true),
            'status' => $result['status'],
            'transaction_id' => $result['transaction_id'],
            'customer_message' => $result['customer_message'],
            'amount' => number_format($amount, 2, '.', ''),
        ], $httpStatus);
    }

    /**
     * Render thermal receipt view for a completed sale.
     */
    public function receipt(Sale $sale): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_if((int) $sale->tenant_id !== (int) $tenant->id, 403);

        $sale->load(['items.product', 'payments', 'shop', 'register', 'user']);
        $etimsQrCode = null;
        $etimsQrUrl = $sale->etims_url ?: $sale->etims_offline_url;
        if ($etimsQrUrl) {
            try {
                $renderer = new ImageRenderer(new RendererStyle(180, 2), new SvgImageBackEnd);
                $etimsQrCode = 'data:image/svg+xml;base64,'.base64_encode((new Writer($renderer))->writeString($etimsQrUrl));
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return view('tenant.pos.receipt', [
            'tenant' => $tenant,
            'sale' => $sale,
            'etimsQrCode' => $etimsQrCode,
            'etimsQrUrl' => $etimsQrUrl,
        ]);
    }

    /**
     * Sales history view.
     */
    public function sales(Request $request): View
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        $user = $request->user();
        $canViewSales = $user?->hasPermission('pos.sales.view') ?? false;
        $canViewPrintJobs = ($user?->hasPermission('print.view') ?? false) || ($user?->hasPermission('printing.view') ?? false);
        abort_unless($canViewSales || $canViewPrintJobs, 403);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'shop_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:completed,held,payment_pending,pending_payment,voided,'.implode(',', PrintJob::STATUSES)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $query = Sale::query()
            ->with(['shop', 'register', 'user', 'payments'])
            ->latest();

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search): void {
                $q->where('receipt_number', 'like', "%{$search}%")
                    ->orWhere('sale_number', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%"));
            });
        }

        if (! empty($filters['shop_id'])) {
            $query->where('shop_id', (int) $filters['shop_id']);
        }
        if (! empty($filters['status'])) {
            $posStatuses = ['completed', 'held', 'payment_pending', 'pending_payment', 'voided'];
            in_array($filters['status'], $posStatuses, true)
                ? $query->where('status', $filters['status'])
                : $query->whereRaw('1 = 0');
        }
        if (! empty($filters['date_from'])) $query->whereDate('created_at', '>=', $filters['date_from']);
        if (! empty($filters['date_to'])) $query->whereDate('created_at', '<=', $filters['date_to']);

        $sales = $canViewSales
            ? $query->paginate(20, ['*'], 'sales_page')->withQueryString()
            : Sale::query()->whereRaw('1 = 0')->paginate(20, ['*'], 'sales_page')->withQueryString();

        $printQuery = PrintJob::query()->with(['shop', 'client', 'statusHistory.changer', 'jobPayments'])->latest();
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $printQuery->where(function ($q) use ($search): void {
                $q->where('job_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%")
                    ->orWhereHas('client', fn ($client) => $client->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"));
            });
        }
        if (! empty($filters['shop_id'])) $printQuery->where('shop_id', (int) $filters['shop_id']);
        if (! empty($filters['status'])) {
            in_array($filters['status'], PrintJob::STATUSES, true)
                ? $printQuery->where('status', $filters['status'])
                : $printQuery->whereRaw('1 = 0');
        }
        if (! empty($filters['date_from'])) $printQuery->whereDate('created_at', '>=', $filters['date_from']);
        if (! empty($filters['date_to'])) $printQuery->whereDate('created_at', '<=', $filters['date_to']);

        $printJobs = $canViewPrintJobs
            ? $printQuery->paginate(20, ['*'], 'print_jobs_page')->withQueryString()
            : PrintJob::query()->whereRaw('1 = 0')->paginate(20, ['*'], 'print_jobs_page')->withQueryString();

        $shops = Shop::query()->orderBy('name')->get();

        return view('tenant.pos.sales', [
            'tenant' => $tenant,
            'sales' => $sales,
            'printJobs' => $printJobs,
            'shops' => $shops,
            'canViewSales' => $canViewSales,
            'canViewPrintJobs' => $canViewPrintJobs,
        ]);
    }

    /**
     * Void a sale.
     */
    public function voidSale(Request $request, Sale $sale): RedirectResponse
    {
        $tenant = TenantContext::getTenant();
        abort_if($tenant === null, 403);
        abort_unless($request->user()?->hasPermission('pos.sale.void'), 403);
        abort_if((int) $sale->tenant_id !== (int) $tenant->id, 403);

        $validated = $request->validate([
            'reason' => ['required_without:void_reason', 'string', 'max:255'],
            'void_reason' => ['required_without:reason', 'string', 'max:300'],
        ]);

        $voidedSale = $this->saleService->voidSale($sale, $request->user(), $validated['reason'] ?? $validated['void_reason']);

        return redirect()->route('tenant.pos.sales')
            ->with('success', "Sale #{$voidedSale->sale_number} has been voided.");
    }

    private function modulePaymentAmount(string $operation, array $payload, int $tenantId): float
    {
        $amount = match ($operation) {
            'gym_day_pass' => $payload['amount'] ?? null,
            'gym_plan_sale' => GymPlan::query()->where('tenant_id', $tenantId)->findOrFail($payload['plan_id'] ?? 0)->price,
            'parcel_intake' => $payload['fee'] ?? null,
            'fleet_dispatch' => $payload['deposit_amount'] ?? null,
            'garage_intake' => $payload['deposit_amount'] ?? null,
            default => null,
        };

        abort_unless(is_numeric($amount), 422, 'A valid payment amount is required.');

        $total = (float) $amount;
        if (in_array($operation, ['gym_day_pass', 'gym_plan_sale'], true) && ($payload['payment_method'] ?? null) === 'split') {
            $cash = $payload['cash_amount'] ?? null;
            abort_unless(
                is_numeric($cash) && (float) $cash > 0 && (float) $cash < $total,
                422,
                'Enter a cash portion greater than zero and less than the total bill.'
            );

            return round($total - (float) $cash, 2);
        }

        return $total;
    }

    private function validateGymSplitAmounts(string $method, float $totalAmount, mixed $cashAmountInput): void
    {
        if ($method !== 'split') {
            return;
        }

        if (! is_numeric($cashAmountInput) || (float) $cashAmountInput <= 0 || (float) $cashAmountInput >= $totalAmount) {
            throw ValidationException::withMessages([
                'cash_amount' => 'Enter a cash portion greater than zero and less than the total amount.',
            ]);
        }

        $mpesaPortion = round($totalAmount - (float) $cashAmountInput, 2);
        if (abs($mpesaPortion - ceil($mpesaPortion)) > 0.00001) {
            throw ValidationException::withMessages([
                'cash_amount' => 'The remaining M-Pesa amount must be a whole number of shillings.',
            ]);
        }
    }

    private function recordGymTenderPayments(
        Request $request,
        int $tenantId,
        CashierShift $lockedShift,
        int $subscriptionId,
        int $memberId,
        string $operation,
        string $method,
        float $totalAmount,
        ?float $cashAmountInput,
        string $referencePrefix,
        string $note,
    ): GymPayment {
        $totalStr = number_format($totalAmount, 2, '.', '');

        if ($method === 'split') {
            $cashAmount = round((float) $cashAmountInput, 2);
            $mpesaAmount = round($totalAmount - $cashAmount, 2);
            $cashStr = number_format($cashAmount, 2, '.', '');
            $mpesaStr = number_format($mpesaAmount, 2, '.', '');

            $mpesaPayment = $this->consumeModuleMpesaPayment(
                $request,
                $tenantId,
                (int) $lockedShift->shop_id,
                $operation,
                $mpesaAmount
            );

            $splitGroup = (string) Str::uuid();
            $splitMeta = [
                'split' => true,
                'split_group' => $splitGroup,
                'total_amount' => $totalStr,
                'cash_amount' => $cashStr,
                'mpesa_amount' => $mpesaStr,
                'mpesa_transaction_id' => $mpesaPayment->id,
            ];
            $splitNote = "{$note} (Split: Cash KES {$cashStr} + M-Pesa KES {$mpesaStr})";

            $cashPayment = GymPayment::create([
                'tenant_id' => $tenantId,
                'shop_id' => $lockedShift->shop_id,
                'subscription_id' => $subscriptionId,
                'member_id' => $memberId,
                'amount' => $cashStr,
                'method' => 'cash',
                'reference' => "{$referencePrefix}-CASH-".strtoupper(Str::random(5)),
                'payment_meta' => $splitMeta,
                'paid_at' => now(),
                'notes' => $splitNote,
            ]);

            $primaryPayment = GymPayment::create([
                'tenant_id' => $tenantId,
                'shop_id' => $lockedShift->shop_id,
                'subscription_id' => $subscriptionId,
                'member_id' => $memberId,
                'amount' => $mpesaStr,
                'method' => 'mpesa',
                'reference' => $mpesaPayment->provider_receipt ?: ($referencePrefix.'-'.strtoupper(Str::random(6))),
                'payment_meta' => $splitMeta,
                'paid_at' => now(),
                'notes' => $splitNote,
            ]);

            $lockedShift->cash_sales = bcadd((string) $lockedShift->cash_sales, $cashStr, 2);
            $lockedShift->expected_cash = $lockedShift->calculateExpectedCash();
            $lockedShift->mpesa_sales = bcadd((string) $lockedShift->mpesa_sales, $mpesaStr, 2);
            $lockedShift->save();

            $accounting = app(AccountingService::class);
            $tenant = TenantContext::getTenant();
            if ($tenant) {
                $accounting->recordModuleRevenueJournal($tenant, $lockedShift->shop, 'cash', $cashStr, "Gym Membership Payment #{$cashPayment->reference}", 'GymPayment', (string) $cashPayment->id, $request->user(), now()->toDateString());
                $accounting->recordModuleRevenueJournal($tenant, $lockedShift->shop, 'mpesa', $mpesaStr, "Gym Membership Payment #{$primaryPayment->reference}", 'GymPayment', (string) $primaryPayment->id, $request->user(), now()->toDateString());
            }

            return $primaryPayment;
        }

        $mpesaPayment = $method === 'mpesa'
            ? $this->consumeModuleMpesaPayment($request, $tenantId, (int) $lockedShift->shop_id, $operation, $totalAmount)
            : null;

        $payment = GymPayment::create([
            'tenant_id' => $tenantId,
            'shop_id' => $lockedShift->shop_id,
            'subscription_id' => $subscriptionId,
            'member_id' => $memberId,
            'amount' => $totalStr,
            'method' => $method,
            'reference' => $mpesaPayment?->provider_receipt ?? "{$referencePrefix}-".strtoupper(Str::random(6)),
            'paid_at' => now(),
            'notes' => $note,
        ]);

        if ($method === 'cash') {
            $lockedShift->cash_sales = bcadd((string) $lockedShift->cash_sales, $totalStr, 2);
            $lockedShift->expected_cash = $lockedShift->calculateExpectedCash();
            $lockedShift->save();
        } else {
            $lockedShift->mpesa_sales = bcadd((string) $lockedShift->mpesa_sales, $totalStr, 2);
            $lockedShift->save();
        }

        if ($tenant = TenantContext::getTenant()) {
            app(AccountingService::class)->recordModuleRevenueJournal($tenant, $lockedShift->shop, $method, $totalStr, "Gym Membership Payment #{$payment->reference}", 'GymPayment', (string) $payment->id, $request->user(), now()->toDateString());
        }

        return $payment;
    }

    private function normalizePaymentPayload(array $payload): array
    {
        $normalized = [];
        foreach ($payload as $key => $value) {
            if (in_array((string) $key, ['_token', '_method', 'mpesa_transaction_id', 'stk_phone', 'manual_mpesa_ref'], true)) {
                continue;
            }
            $normalized[$key] = is_array($value)
                ? $this->normalizePaymentPayload($value)
                : ($value === '' ? null : $value);
        }
        if (($normalized['payment_method'] ?? null) !== 'split') {
            unset($normalized['cash_amount']);
        }
        ksort($normalized);

        return $normalized;
    }

    private function paymentPayloadFingerprint(array $payload): string
    {
        return hash_hmac(
            'sha256',
            json_encode($this->normalizePaymentPayload($payload), JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }

    private function consumeModuleMpesaPayment(
        Request $request,
        int $tenantId,
        int $shopId,
        string $operation,
        float $amount
    ): MpesaTransaction {
        $transactionId = $request->integer('mpesa_transaction_id');
        if ($transactionId < 1) {
            if (! $request->expectsJson()) {
                throw ValidationException::withMessages([
                    'payment_method' => 'Send the M-Pesa prompt and wait for confirmation before completing this payment.',
                ]);
            }
            abort(422, 'Send the M-Pesa prompt and wait for confirmation before completing this payment.');
        }

        return DB::transaction(function () use ($request, $tenantId, $shopId, $operation, $amount, $transactionId): MpesaTransaction {
            $transaction = MpesaTransaction::query()->lockForUpdate()->findOrFail($transactionId);
            abort_unless((int) $transaction->tenant_id === $tenantId
                && (int) $transaction->shop_id === $shopId
                && $request->user()->canAccessShop($shopId), 404);
            abort_unless($transaction->operation_type === $operation
                && $transaction->status === 'confirmed'
                && $transaction->operation_completed_at === null, 409, 'A confirmed, unused M-Pesa payment is required.');

            $expectedFingerprint = $this->paymentPayloadFingerprint(
                $request->except(['_token', '_method', 'mpesa_transaction_id', 'stk_phone', 'manual_mpesa_ref'])
            );
            abort_unless(hash_equals((string) $transaction->operation_fingerprint, $expectedFingerprint), 409, 'The checkout details changed after the STK request. Start a new payment prompt.');
            abort_if(abs($amount - ceil($amount)) > 0.00001, 422, 'M-Pesa STK payments must be a whole number of shillings.');
            abort_unless(bccomp((string) $transaction->amount, number_format(ceil($amount), 2, '.', ''), 2) === 0, 409, 'The confirmed M-Pesa amount does not match this checkout.');

            $transaction->forceFill(['operation_completed_at' => now()])->save();

            return $transaction;
        });
    }
}
