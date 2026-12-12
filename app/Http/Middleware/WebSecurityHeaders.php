<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class WebSecurityHeaders
{
    /**
     * Apply baseline security headers across all web routes (public, tenant, and platform).
     * Platform routes further tighten CSP with per-request script nonces via PlatformSecurityHeaders.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = base64_encode(random_bytes(18));
        $request->attributes->set('csp_nonce', $nonce);
        $response = $next($request);

        if (! $response->headers->has('Content-Security-Policy')) {
            $styleSrc = "'self' 'nonce-{$nonce}'";
            // Inline style attributes remain necessary for existing data-driven UI.
            // Inline <style> elements are nonce-bound to limit CSS injection risk.
            $styleAttrSrc = "'unsafe-inline'";
            $scriptSrc = "'self' 'unsafe-inline'";
            $fontSrc = "'self' data:";
            $connectSrc = "'self'";
            $imgSrc = $this->imgSrcDirective();

            if (app()->environment('local') && app(Vite::class)->isRunningHot()) {
                $hotOrigin = rtrim(trim((string) @file_get_contents(app(Vite::class)->hotFile())), '/');
                $parts = parse_url($hotOrigin);
                $host = $parts['host'] ?? '127.0.0.1';
                $port = isset($parts['port']) ? ':'.$parts['port'] : '';
                $devOrigins = "http://{$host}{$port} http://localhost{$port} http://127.0.0.1{$port}";
                $wsOrigins = "ws://{$host}{$port} ws://localhost{$port} ws://127.0.0.1{$port}";

                $styleSrc .= " {$devOrigins}";
                $scriptSrc .= " {$devOrigins}";
                $fontSrc .= " {$devOrigins}";
                $connectSrc .= " {$devOrigins} {$wsOrigins}";
            }

            $response->headers->set(
                'Content-Security-Policy',
                "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; img-src {$imgSrc}; font-src {$fontSrc}; connect-src {$connectSrc}; style-src {$styleSrc}; style-src-attr {$styleAttrSrc}; script-src {$scriptSrc}"
            );
        }

        $this->nonceInlineStyleElements($response, $nonce);

        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        if ($request->isSecure() && app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }

    private function nonceInlineStyleElements(Response $response, string $nonce): void
    {
        $contentType = (string) $response->headers->get('Content-Type');
        $content = $response->getContent();
        if (! str_contains($contentType, 'text/html') || ! is_string($content)) {
            return;
        }

        $response->setContent(preg_replace_callback(
            '/<style\b(?![^>]*\bnonce\s*=)([^>]*)>/i',
            fn (array $match): string => '<style nonce="'.htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8').'"'.$match[1].'>',
            $content,
        ) ?? $content);
    }

    private function imgSrcDirective(): string
    {
        $sources = ["'self'", 'data:', 'blob:'];

        foreach ([config('filesystems.disks.s3.url'), config('app.asset_url')] as $url) {
            if (! is_string($url) || trim($url) === '') {
                continue;
            }

            $parts = parse_url(trim($url));
            if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                continue;
            }

            $port = isset($parts['port']) ? ':'.$parts['port'] : '';
            $sources[] = $parts['scheme'].'://'.$parts['host'].$port;
            if ($parts['scheme'] === 'http') {
                $sources[] = 'https://'.$parts['host'].$port;
            }
        }

        return implode(' ', array_values(array_unique($sources)));
    }
}
