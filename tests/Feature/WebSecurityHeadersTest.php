<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebSecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_route_receives_security_headers(): void
    {
        $response = $this->get('/');

        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString('style-src \'self\' \'nonce-', $csp);
        $this->assertStringNotContainsString("'unsafe-inline'", $this->directive($csp, 'style-src'));
    }

    public function test_tenant_login_route_receives_security_headers(): void
    {
        $response = $this->get(route('tenant.login'));

        $response->assertStatus(200);
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString("'unsafe-inline'", $this->directive($csp, 'style-src'));
        $this->assertStringContainsString("style-src-attr 'unsafe-inline'", $csp);
        if (preg_match('/<style\\b/i', (string) $response->getContent())) {
            preg_match('/style-src \'self\' \'nonce-([^\']+)\'/i', $csp, $nonceMatch);
            $this->assertNotEmpty($nonceMatch[1] ?? null);
            $this->assertStringContainsString('nonce="'.$nonceMatch[1].'"', (string) $response->getContent());
        }
    }

    public function test_platform_login_retains_nonce_csp_and_security_headers(): void
    {
        $response = $this->get(route('platform.login'));

        $response->assertStatus(200);
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("'nonce-", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringNotContainsString("'unsafe-inline'", $this->directive($csp, 'style-src'));
    }

    public function test_csp_img_src_includes_configured_s3_origin_and_blob(): void
    {
        config(['filesystems.disks.s3.url' => 'https://fls-test-bucket.laravel.cloud']);

        $response = $this->get(route('tenant.login'));

        $response->assertStatus(200);
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $imgSrc = $this->directive($csp, 'img-src');
        $this->assertStringContainsString("'self'", $imgSrc);
        $this->assertStringContainsString('data:', $imgSrc);
        $this->assertStringContainsString('blob:', $imgSrc);
        $this->assertStringContainsString('https://fls-test-bucket.laravel.cloud', $imgSrc);
    }

    private function directive(string $csp, string $name): string
    {
        foreach (explode(';', $csp) as $directive) {
            if (str_starts_with(trim($directive), $name.' ')) {
                return trim($directive);
            }
        }

        return '';
    }
}
