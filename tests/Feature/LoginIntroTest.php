<?php

namespace Tests\Feature;

use App\Models\PlatformUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginIntroTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_login_intro_is_rendered_once_per_session(): void
    {
        $firstVisit = $this->get(route('platform.login'))
            ->assertOk()
            ->assertSee('lake-loader')
            ->assertSee('data-intro="1"', false);

        $firstVisit->assertSessionHas('login_intro_played', true);

        $this->get(route('platform.login'))
            ->assertOk()
            ->assertDontSee('lake-loader')
            ->assertDontSee('data-intro="1"', false);
    }

    public function test_tenant_login_uses_the_same_once_per_session_gate(): void
    {
        $this->get(route('tenant.login'))
            ->assertOk()
            ->assertSee('lake-loader')
            ->assertSessionHas('login_intro_played', true);

        $this->get(route('tenant.login'))
            ->assertOk()
            ->assertDontSee('lake-loader');
    }

    public function test_login_validation_error_does_not_replay_the_intro(): void
    {
        $this->get(route('platform.login'))->assertSee('lake-loader');

        $this->from(route('platform.login'))
            ->post(route('platform.login.store'), [
                'email' => 'unknown@example.test',
                'password' => 'incorrect-password',
            ])
            ->assertRedirect(route('platform.login'))
            ->assertSessionHasErrors('email');

        $this->get(route('platform.login'))
            ->assertOk()
            ->assertDontSee('lake-loader');
    }

    public function test_logout_clears_the_intro_gate_for_the_next_login_visit(): void
    {
        $this->get(route('platform.login'))->assertSee('lake-loader');
        $user = PlatformUser::factory()->create();

        $this->actingAs($user, 'platform')
            ->post(route('platform.logout'))
            ->assertRedirect(route('platform.login'));

        $this->get(route('platform.login'))
            ->assertOk()
            ->assertSee('lake-loader')
            ->assertSee('data-reset-storage="1"', false)
            ->assertSessionHas('login_intro_played', true);
    }

    public function test_loader_supports_reduced_motion_and_stays_within_payload_budget(): void
    {
        $partial = file_get_contents(resource_path('views/partials/loader-lake.blade.php'));
        $css = file_get_contents(resource_path('css/lake-loader.css'));
        $js = file_get_contents(resource_path('js/lake-loader.js'));

        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $js);
        $this->assertStringContainsString('Powered by LAKENODE TECHNOLOGIES 2026', $partial);
        $this->assertStringNotContainsString('lake-wordmark', $partial);
        $this->assertStringNotContainsString('Skip intro', $partial);
        $this->assertStringNotContainsString('SangoPOS', $partial);
        $this->assertStringNotContainsString('lake-skip', $css);
        $this->assertStringNotContainsString('const skip', $js);
        $this->assertStringContainsString('width: clamp(180px, 33vw, 330px)', $css);
        $this->assertStringContainsString('animation: lake-fill 8s 400ms', $css);
        $this->assertLessThanOrEqual(8192, strlen($partial) + strlen($css));
    }
}
