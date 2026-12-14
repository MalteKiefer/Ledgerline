<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_hardening_headers_are_always_present(): void
    {
        $response = $this->get('/');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'no-referrer');
        $response->assertHeader('X-DNS-Prefetch-Control', 'off');
    }

    public function test_csp_is_sent_outside_local_and_locks_down_the_shell(): void
    {
        // The test environment is not 'local', so the CSP is applied.
        $this->actingAs(User::factory()->admin()->create());
        $csp = $this->get('/dashboard')->assertOk()->headers->get('Content-Security-Policy');

        $this->assertNotNull($csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        // object-src allows blob: (in-app PDF viewer) but no remote plugins.
        $this->assertStringContainsString('object-src blob:', $csp);
        $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval'", $csp);
        $this->assertStringNotContainsString("'unsafe-eval'", $csp);
        $scriptSrc = collect(explode('; ', $csp))->first(fn ($d) => str_starts_with($d, 'script-src'));
        $this->assertStringNotContainsString("'unsafe-inline'", (string) $scriptSrc);
        $this->assertStringNotContainsString('script-src https:', $csp);
        $this->assertStringContainsString("script-src-attr 'none'", $csp);
        foreach (['/files', '/gallery', '/finance'] as $path) {
            $policy = (string) $this->get($path)->assertOk()->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval' ", $policy);
            $this->assertStringNotContainsString("'unsafe-eval'", $policy);
        }

    }

    public function test_redirects_and_json_do_not_inherit_the_application_shell_policy(): void
    {
        $redirect = (string) $this->get('/')->assertRedirect()->headers->get('Content-Security-Policy');
        $json = (new SecurityHeaders)->handle(request(), fn () => response()->json([]));

        foreach ([$redirect, (string) $json->headers->get('Content-Security-Policy')] as $policy) {
            $this->assertStringNotContainsString('unsafe-eval', $policy);
            $this->assertStringContainsString("frame-src 'none'", $policy);
            $this->assertStringContainsString("worker-src 'none'", $policy);
        }
    }

    public function test_unmatched_routes_and_api_errors_use_the_strict_default_policy(): void
    {
        $notFound = $this->get('/missing-document')->assertNotFound();
        $api = $this->getJson('/api/v1/me')->assertUnauthorized();
        $unlock = route('public.share.unlock', 'sample');
        for ($i = 0; $i < 10; $i++) {
            $this->postJson($unlock)->assertGone();
        }
        $throttled = $this->postJson($unlock)->assertTooManyRequests()->assertHeader('Retry-After');

        foreach ([$notFound, $api, $throttled] as $response) {
            $policy = (string) $response->assertHeader('X-Content-Type-Options', 'nosniff')
                ->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("script-src 'self';", $policy);
            $this->assertStringContainsString("script-src-attr 'none';", $policy);
            $this->assertStringNotContainsString('unsafe-eval', $policy);
        }
    }

    public function test_only_map_views_allow_street_tiles_and_place_search(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $policy = $this->get('/explore')->assertOk()->headers->get('Content-Security-Policy');
        $this->assertIsString($policy);
        $this->assertStringContainsString("img-src 'self' data: blob: https://tile.openstreetmap.org;", $policy);
        $this->assertSame(1, substr_count($policy, 'tile.openstreetmap.org'));
        $this->assertStringContainsString("connect-src 'self' https://photon.komoot.io/api/;", $policy);
        $this->assertSame(1, substr_count($policy, 'photon.komoot.io'));
        $gallery = (string) $this->get('/gallery')->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("img-src 'self' data: blob: https://tile.openstreetmap.org;", $gallery);
        $this->assertStringNotContainsString('tile.openstreetmap.org', (string) $this->get('/files')->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("connect-src 'self' https://photon.komoot.io/api/;", $gallery);
        $this->assertStringNotContainsString('photon.komoot.io', (string) $this->get('/files')->headers->get('Content-Security-Policy'));
    }

    public function test_sensitive_profile_routes_block_embedded_frames_and_plugin_objects(): void
    {
        $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()]);
        foreach (['account', 'devices', 'encryption', 'export', 'security', 'sessions'] as $profile) {
            $response = $this->get(route('profile.'.$profile))->assertOk();
            $policy = (string) $response->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval' ", $policy);
            $this->assertStringNotContainsString("'unsafe-eval'", $policy);
            $this->assertStringContainsString("object-src 'none'", $policy);
            $this->assertStringContainsString("frame-src 'none'", $policy);
        }
    }

    public function test_guest_credential_pages_forbid_dynamic_script_evaluation(): void
    {
        foreach (['/login', '/forgot-password'] as $path) {
            $policy = (string) $this->get($path)->assertOk()->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("script-src 'self';", $policy);
            $this->assertStringNotContainsString('unsafe-eval', $policy);
            $this->assertStringContainsString("object-src 'none'", $policy);
        }
    }

    public function test_public_shares_allow_only_the_webassembly_evaluation_needed_by_share_crypto(): void
    {
        $policy = (string) $this->get(route('public.share.show', 'sample'))->assertOk()
            ->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("script-src 'self' 'wasm-unsafe-eval';", $policy);
        $this->assertStringNotContainsString("'unsafe-eval'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringNotContainsString('tile.openstreetmap.org', $policy);
    }

    public function test_only_html_opts_out_of_edge_transformations(): void
    {
        $html = $this->get('/login')->assertOk();
        $this->assertTrue($html->headers->hasCacheControlDirective('no-transform'));
        $this->assertTrue($html->headers->hasCacheControlDirective('private'));

        $json = (new SecurityHeaders)->handle(request(), fn () => response()->json([]));
        $this->assertFalse($json->headers->hasCacheControlDirective('no-transform'));
    }

    public function test_stricter_blob_sandbox_is_not_replaced_by_the_app_policy(): void
    {
        $policy = "default-src 'none'; sandbox";
        $result = (new SecurityHeaders)->handle(request(), fn () => response('', 200, ['Content-Security-Policy' => $policy]));

        $this->assertSame($policy, $result->headers->get('Content-Security-Policy'));
    }

    public function test_hsts_is_sent_only_when_secure_cookies_are_configured(): void
    {
        $this->assertNull($this->get('/')->headers->get('Strict-Transport-Security'));

        config(['session.secure' => true]);
        $this->get('/')->assertHeader('Strict-Transport-Security', 'max-age=63072000; includeSubDomains; preload');
    }
}
