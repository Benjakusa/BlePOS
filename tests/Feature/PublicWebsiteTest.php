<?php

namespace Tests\Feature;

use App\Http\Middleware\StartBleposSession;
use App\Services\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Tests\TestCase;

class PublicWebsiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_homepage_displays_marketing_sections_and_existing_sign_in_routes(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('businesses everywhere')
            ->assertSee('SangoPOS SOLUTIONS')
            ->assertSee('TOOLS FOR YOUR DAILY OPERATIONS')
            ->assertSee('Agrovet: support purchase records, batch tracking and farmer or customer balances.', false)
            ->assertSee('SangoPOS Business Systems')
            ->assertSee(route('public.sign-in'), false)
            ->assertSee('aria-controls="sango-mobile-menu"', false);
    }

    public function test_public_sign_in_links_open_existing_authentication_pages(): void
    {
        $this->get(route('public.sign-in'))
            ->assertOk()
            ->assertSee(route('tenant.login', ['intro' => 1]), false)
            ->assertSee(route('platform.login', ['intro' => 1]), false);
        $this->get(route('tenant.login'))->assertOk()->assertSee('Sign In');
        $this->get(route('platform.login'))->assertOk();
    }

    public function test_get_started_page_shows_current_sales_contact_details(): void
    {
        config([
            'public_site.email' => 'sales@sangopos.co.ke',
            'public_site.whatsapp' => '254751346620',
            'public_site.location' => 'PO BOX 111-40100 KISUMU',
        ]);

        $this->get(route('public.contact'))
            ->assertOk()
            ->assertSee('sales@sangopos.co.ke')
            ->assertSee('0751346620')
            ->assertSee('https://wa.me/254751346620', false)
            ->assertSee('PO BOX 111-40100 KISUMU');
    }

    public function test_public_homepage_does_not_start_a_tenant_scoped_session(): void
    {
        TenantContext::clear();

        $this->get(route('home'))->assertOk();

        $homeRouteMiddleware = Route::gatherRouteMiddleware(Route::getRoutes()->getByName('home'));
        $this->assertNotContains(StartBleposSession::class, $homeRouteMiddleware);
        $this->assertNotContains(ShareErrorsFromSession::class, $homeRouteMiddleware);
        $this->assertNotContains(PreventRequestForgery::class, $homeRouteMiddleware);
    }
}
