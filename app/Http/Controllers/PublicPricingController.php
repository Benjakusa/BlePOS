<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use Illuminate\View\View;

class PublicPricingController extends Controller
{
    public function index(): View
    {
        $plans = Plan::query()
            ->where('is_active', true)
            ->whereIn('code', ['starter', 'growth', 'enterprise', 'starter-perpetual', 'growth-perpetual', 'enterprise-perpetual'])
            ->where(function ($query): void {
                $query->where(function ($recurring): void {
                    $recurring->where('pricing_model', 'recurring')
                        ->where(fn ($prices) => $prices->where('monthly_price', '>', 0)->orWhere('annual_price', '>', 0));
                })->orWhere(function ($oneOff): void {
                    $oneOff->where('pricing_model', 'one_off')
                        ->where('one_time_package_price', '>', 0)
                        ->where('annual_support_price', '>', 0);
                });
            })
            ->orderByRaw("CASE WHEN pricing_model = 'recurring' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN code LIKE 'starter%' THEN 1 WHEN code LIKE 'growth%' THEN 2 WHEN code LIKE 'enterprise%' THEN 3 ELSE 4 END")
            ->get();

        return view('public-site.pricing', compact('plans'));
    }
}
