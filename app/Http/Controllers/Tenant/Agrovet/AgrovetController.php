<?php

namespace App\Http\Controllers\Tenant\Agrovet;

use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Models\AgrovetCreditLedger;
use App\Models\AgrovetCustomer;
use App\Models\AgrovetProduct;
use App\Models\AgrovetPurchase;
use App\Models\AgrovetSale;
use App\Models\AgrovetSupplier;
use App\Models\CatalogItem;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Services\AccountingService;
use App\Services\InventoryService;
use App\Services\ModulePaymentService;
use App\Services\ShopContext;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AgrovetController extends Controller
{
    public function __construct(
        private readonly ModulePaymentService $payments,
        private readonly InventoryService $inventory,
    ) {}

    public function index(): View
    {
        $products = AgrovetProduct::query()
            ->where('is_active', true)
            ->whereHas('inventoryProduct', fn ($query) => $query->where('is_active', true))
            ->with(['inventoryProduct.stocks', 'shop'])
            ->orderBy('name')
            ->get();

        $products->each(function (AgrovetProduct $product): void {
            $stock = $product->inventoryProduct?->stocks->firstWhere('shop_id', $product->shop_id);
            $product->setAttribute('on_hand', (float) ($stock?->quantity ?? 0));
        });

        $lowStockProducts = $products->filter(fn (AgrovetProduct $product): bool => (float) $product->reorder_level > 0
            && (float) $product->on_hand <= (float) $product->reorder_level
        );
        $inventoryProductIds = $products->pluck('inventory_product_id')->unique()->values();

        return view('tenant.agrovet.index', [
            'products' => $products,
            'productCount' => $inventoryProductIds->count(),
            'lowStock' => $lowStockProducts->count(),
            'creditCustomers' => AgrovetCustomer::where('credit_balance', '>', 0)->count(),
            'todaySales' => AgrovetSale::whereDate('sold_at', today())->count()
                + Sale::whereDate('sold_at', today())->whereHas('items', fn ($query) => $query->whereIn('product_id', $inventoryProductIds))->count(),
        ]);
    }

    public function products(): View|RedirectResponse
    {
        return redirect()->route('tenant.inventory.index');
    }

    public function customers(): View
    {
        return view('tenant.agrovet.customers', ['customers' => AgrovetCustomer::withoutTrashed()->paginate(20)]);
    }

    public function createCustomer(): View
    {
        return view('tenant.agrovet.customers-create');
    }

    public function storeCustomer(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'village' => 'nullable|string',
            'credit_limit' => 'required|numeric|min:0',
        ]);
        AgrovetCustomer::create($data);

        return redirect()->route('tenant.agrovet.customers')->with('success', 'Customer added.');
    }

    public function purchases(): View
    {
        return view('tenant.agrovet.purchases', ['purchases' => AgrovetPurchase::with(['supplier', 'product'])->paginate(20)]);
    }

    public function createPurchase(): View
    {
        return view('tenant.agrovet.purchases-create', [
            'products' => AgrovetProduct::where('is_active', true)->whereHas('inventoryProduct', fn ($query) => $query->where('is_active', true))->with(['inventoryProduct.stocks', 'shop'])->get(),
            'suppliers' => AgrovetSupplier::withoutTrashed()->get(),
        ]);
    }

    public function storePurchase(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'supplier_id' => 'nullable|integer',
            'product_id' => 'required|integer',
            'batch_number' => 'nullable|string',
            'expiry_date' => 'nullable|date',
            'quantity' => 'required|numeric|min:0.001',
            'unit_cost' => 'required|numeric|min:0',
        ]);
        DB::transaction(function () use ($data, $r): void {
            $agrovetProduct = AgrovetProduct::with(['inventoryProduct', 'shop'])->lockForUpdate()->findOrFail($data['product_id']);
            $inventoryProduct = Product::query()->lockForUpdate()->findOrFail($agrovetProduct->inventory_product_id);
            $inventoryProduct->update(['cost_price' => $data['unit_cost']]);
            $purchase = AgrovetPurchase::create([
                ...$data,
                'total_cost' => $data['quantity'] * $data['unit_cost'],
                'purchased_at' => now(),
            ]);

            $this->inventory->receiveStock(
                product: $inventoryProduct,
                shop: $agrovetProduct->shop,
                quantity: (string) $data['quantity'],
                user: $r->user(),
                referenceId: (string) $purchase->id,
                unitCost: (string) $data['unit_cost'],
            );
        });

        return redirect()->route('tenant.agrovet.purchases')->with('success', 'Purchase recorded.');
    }

    public function sales(): View
    {
        return view('tenant.agrovet.sales', ['sales' => AgrovetSale::with(['customer', 'product.inventoryProduct'])->paginate(20)]);
    }

    public function createSale(): View
    {
        return view('tenant.agrovet.sales-create', [
            'products' => AgrovetProduct::where('is_active', true)
                ->whereHas('inventoryProduct', fn ($query) => $query->where('is_active', true)->whereHas('catalogItem', fn ($catalog) => $catalog->where('is_active', true)))
                ->with(['inventoryProduct.catalogItem', 'inventoryProduct.stocks', 'shop'])
                ->get(),
            'customers' => AgrovetCustomer::where('is_active', true)->get(),
        ]);
    }

    public function storeSale(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'customer_id' => 'nullable|required_if:payment_type,credit|integer',
            'product_id' => 'required|integer',
            'quantity' => 'required|numeric|min:0.001',
            'payment_type' => 'required|in:cash,credit,mpesa',
            'reference' => 'nullable|string',
        ]);
        $tenant = TenantContext::getTenant();
        $saleNumber = 'AV-'.date('Ymd').'-'.strtoupper(substr(uniqid(), 0, 5));
        DB::transaction(function () use ($data, $tenant, $saleNumber, $r): void {
            $agrovetProduct = AgrovetProduct::query()
                ->where('is_active', true)
                ->lockForUpdate()
                ->findOrFail($data['product_id']);
            $product = Product::query()->lockForUpdate()->findOrFail($agrovetProduct->inventory_product_id);
            $shop = Shop::query()->findOrFail($agrovetProduct->shop_id);
            abort_unless((int) $agrovetProduct->tenant_id === (int) $tenant->id && (int) $shop->tenant_id === (int) $tenant->id, 404);
            $catalogItem = CatalogItem::query()->where('tenant_id', $tenant->id)->where('product_id', $product->id)->where('is_active', true)->firstOrFail();
            $stock = InventoryStock::query()->where('tenant_id', $tenant->id)->where('shop_id', $shop->id)->where('product_id', $product->id)->lockForUpdate()->first();
            $available = max(0, (float) ($stock?->quantity ?? 0) - (float) ($stock?->reserved_quantity ?? 0));
            abort_if((float) $data['quantity'] > $available, 422, 'Insufficient available stock for this sale.');
            $total = (float) $data['quantity'] * (float) $catalogItem->selling_price;

            $payMeta = null;
            if ($data['payment_type'] !== 'credit') {
                $payMeta = $this->payments->preparePayment(
                    $tenant->id,
                    TenantContext::getShopId(),
                    $data['payment_type'] === 'mpesa' ? 'mpesa' : 'cash',
                    $total,
                    'agrovet',
                    $data['reference'] ?? null,
                );
            }

            $customer = null;
            if ($data['payment_type'] === 'credit' && ! empty($data['customer_id'])) {
                $customer = AgrovetCustomer::query()->lockForUpdate()->findOrFail($data['customer_id']);
                abort_if($customer->credit_balance + $total > $customer->credit_limit, 422, 'Credit limit exceeded.');
            }

            $sale = AgrovetSale::create([
                'customer_id' => $customer?->id,
                'product_id' => $agrovetProduct->id,
                'quantity' => $data['quantity'],
                'sale_number' => $saleNumber,
                'total_amount' => $total,
                'payment_type' => $data['payment_type'],
                'reference' => $data['reference'] ?? null,
                'payment_meta' => $payMeta,
                'sold_at' => now(),
            ]);

            $this->inventory->adjustStock(
                product: $product,
                shop: $shop,
                quantityDelta: -abs((float) $data['quantity']),
                type: StockMovementType::SALE,
                user: $r->user(),
                reason: "Agrovet Sale #{$saleNumber}",
                referenceType: AgrovetSale::class,
                referenceId: (string) $sale->id,
            );

            if ($customer !== null) {
                AgrovetCreditLedger::create([
                    'customer_id' => $customer->id,
                    'type' => 'sale',
                    'amount' => $total,
                    'reference' => $saleNumber,
                ]);
                $customer->increment('credit_balance', $total);
            }

            app(AccountingService::class)->recordAgrovetSaleJournal($sale, $r->user());
        });

        return redirect()->route('tenant.agrovet.sales')->with('success', 'Sale recorded.');
    }

    public function repayCredit(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'customer_id' => 'required|integer',
            'amount' => 'required|numeric|min:0.01',
            'method' => 'required|in:cash,mpesa',
            'reference' => 'nullable|string',
        ]);
        $customer = AgrovetCustomer::findOrFail($data['customer_id']);
        $tenant = TenantContext::getTenant();
        $payMeta = $this->payments->preparePayment($tenant->id, TenantContext::getShopId(), $data['method'], $data['amount'], 'agrovet', $data['reference'] ?? null);

        $rep = AgrovetCreditLedger::create([
            'customer_id' => $customer->id,
            'type' => 'repayment',
            'amount' => $data['amount'],
            'reference' => $data['reference'] ?? null,
            'method' => $data['method'],
            'payment_meta' => $payMeta,
        ]);
        $customer->decrement('credit_balance', min($data['amount'], $customer->credit_balance));
        app(AccountingService::class)->recordModuleRevenueJournal(
            tenant: $tenant,
            shop: ShopContext::getShop(),
            method: (string) $data['method'],
            amount: (string) $data['amount'],
            description: 'Agrovet Credit Repayment '.($rep->reference ? "#{$rep->reference}" : "#{$rep->id}"),
            referenceType: 'AgrovetCreditRepayment',
            referenceId: (string) $rep->id,
            user: $r->user(),
            entryDate: now()->toDateString(),
            creditCode: '1040'
        );

        return back()->with('success', 'Repayment recorded.');
    }

    public function creditLedger(AgrovetCustomer $customer): View
    {
        $ledger = AgrovetCreditLedger::where('customer_id', $customer->id)->orderByDesc('created_at')->paginate(30);
        $aging = $this->computeAging($customer);

        return view('tenant.agrovet.credit-ledger', compact('customer', 'ledger', 'aging'));
    }

    private function computeAging(AgrovetCustomer $customer): array
    {
        $entries = AgrovetCreditLedger::where('customer_id', $customer->id)->where('type', 'sale')->get();
        $buckets = ['0_30' => 0, '31_60' => 0, '61_90' => 0, 'over_90' => 0];
        foreach ($entries as $e) {
            $days = Carbon::parse($e->created_at)->diffInDays(now());
            if ($days <= 30) {
                $buckets['0_30'] += $e->amount;
            } elseif ($days <= 60) {
                $buckets['31_60'] += $e->amount;
            } elseif ($days <= 90) {
                $buckets['61_90'] += $e->amount;
            } else {
                $buckets['over_90'] += $e->amount;
            }
        }

        return $buckets;
    }
}
