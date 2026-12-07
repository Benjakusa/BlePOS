<?php

namespace Tests\Unit;

use App\Models\Shop;
use App\Models\Tenant;
use App\Services\ShopContext;
use App\Services\TenantContext;
use App\Support\SeederScopeContext;
use Tests\TestCase;

class SeederScopeContextTest extends TestCase
{
    protected function tearDown(): void
    {
        TenantContext::clear();
        ShopContext::clear();

        parent::tearDown();
    }

    public function test_seeder_scope_restores_the_explicit_tenant_and_shop(): void
    {
        $tenant = new Tenant;
        $shop = new Shop;
        TenantContext::setTenant($tenant);
        ShopContext::setShop($shop);

        $scope = new SeederScopeContext;
        $this->assertTrue(TenantContext::allowsAllTenants());
        $this->assertTrue(ShopContext::allowsAllShops());

        unset($scope);

        $this->assertSame($tenant, TenantContext::getTenant());
        $this->assertFalse(TenantContext::allowsAllTenants());
        $this->assertSame($shop, ShopContext::getShop());
        $this->assertFalse(ShopContext::allowsAllShops());
    }

    public function test_seeder_scope_does_not_enable_all_tenants_or_shops_by_default(): void
    {
        TenantContext::clear();
        ShopContext::clear();

        $scope = new SeederScopeContext;
        unset($scope);

        $this->assertNull(TenantContext::getTenant());
        $this->assertFalse(TenantContext::allowsAllTenants());
        $this->assertNull(ShopContext::getShop());
        $this->assertFalse(ShopContext::allowsAllShops());
    }
}
