<?php

namespace App\Support;

use App\Models\Shop;
use App\Models\Tenant;
use App\Services\ShopContext;
use App\Services\TenantContext;

/** Explicit all-tenant scope for trusted database seeding only. */
class SeederScopeContext
{
    private ?Tenant $tenant;

    private bool $allTenantsAllowed;

    private ?Shop $shop;

    private bool $allShopsAllowed;

    public function __construct()
    {
        $this->tenant = TenantContext::getTenant();
        $this->allTenantsAllowed = TenantContext::allowsAllTenants();
        $this->shop = ShopContext::getShop();
        $this->allShopsAllowed = ShopContext::allowsAllShops();

        TenantContext::allowAllTenants();
        ShopContext::allowAllShops();
    }

    public function __destruct()
    {
        if ($this->tenant !== null) {
            TenantContext::setTenant($this->tenant);
        } elseif ($this->allTenantsAllowed) {
            TenantContext::allowAllTenants();
        } else {
            TenantContext::clear();
        }

        if ($this->shop !== null) {
            ShopContext::setShop($this->shop);
        } elseif ($this->allShopsAllowed) {
            ShopContext::allowAllShops();
        } else {
            ShopContext::clear();
        }
    }
}
