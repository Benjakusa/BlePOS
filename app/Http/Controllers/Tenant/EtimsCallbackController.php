<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\Tenant;
use App\Services\Etims\EtimsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Uzapoint\Digitax\Callbacks\CallbackToken;
use Uzapoint\Digitax\Callbacks\DigitaxCallback;

class EtimsCallbackController extends Controller
{
    public function __invoke(Request $request, string $token, EtimsService $etims): JsonResponse
    {
        $validated = $request->validate([
            'event' => ['required', 'string', 'in:sale.sync,item.sync'],
            'data' => ['required', 'array'],
        ]);
        $tenant = Tenant::query()->where('etims_callback_token_hash', CallbackToken::hash($token))->firstOrFail();
        $callback = DigitaxCallback::fromArray($validated);
        if ($callback->isItemSync()) {
            return response()->json(['received' => true]);
        }

        $traderInvoiceNumber = (string) ($callback->data['trader_invoice_number'] ?? '');
        abort_if($traderInvoiceNumber === '', 422, 'DigiTax callback is missing its trader invoice number.');
        $sale = Sale::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('sale_number', $traderInvoiceNumber)
            ->firstOrFail();
        $digitaxSaleId = $callback->data['digitax_id'] ?? $callback->data['id'] ?? null;
        abort_if($sale->digitax_sale_id && $digitaxSaleId && ! hash_equals((string) $sale->digitax_sale_id, (string) $digitaxSaleId), 409, 'DigiTax sale ID does not match this local sale.');

        $result = $etims->applyCallback((int) $tenant->id, $sale, $callback);

        return response()->json(['received' => true, 'status' => $result->status]);
    }
}
