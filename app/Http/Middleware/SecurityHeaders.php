<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ThemeBootstrap;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * App-wide security headers, incl. a Content-Security-Policy that acts as a
 * defence-in-depth backstop: even if untrusted content ever reached the app
 * origin, it could not load remote scripts, be framed, or post elsewhere.
 *
 * Credential and public share pages disallow dynamic JavaScript evaluation.
 * The public share CSP permits only WebAssembly compilation for client crypto.
 * Authenticated views still use the standard Alpine build. Untrusted email
 * bodies have a separate sandbox and script-less policy.
 *
 * The CSP is skipped only for the local Vite dev server / HMR (which
 * injects an inline client and connects to its own origin) keeps working.
 */
final class SecurityHeaders
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Keep Cloudflare from injecting an inline detection script into the vault shell.
        $html = str_starts_with((string) $response->headers->get('Content-Type'), 'text/html');
        if ($html) {
            $response->headers->addCacheControlDirective('no-transform');
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-DNS-Prefetch-Control', 'off');
        // Isolate this browsing context group from cross-origin openers/popups
        // (mitigates cross-window attacks; harmless for a same-origin SPA).
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        // Deny access to powerful browser features the app never uses.
        $response->headers->set(
            'Permissions-Policy',
            'geolocation=(), camera=(), microphone=(), payment=(), usb=()'
        );

        // Pin HTTPS only when the deployment is actually served over TLS
        // (secure session cookies configured); never on a plaintext local box.
        // Include preload so the domain can be added to the browser HSTS list,
        // closing the first-visit downgrade window on the passphrase page.
        if (config('session.secure')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=63072000; includeSubDomains; preload');
        }

        // Encrypted blob responses already carry a stricter sandbox policy.
        $hot = app()->environment('local') && Vite::isRunningHot();
        if (! $hot && ! $response->headers->has('Content-Security-Policy')) {
            $shell = $request->attributes->get('ledgerline.app-shell');
            $appShell = $html && $response->isSuccessful() && is_string($shell) && in_array($shell, ['classic', 'strict'], true)
                ? $shell
                : null;
            $publicShare = $html && $response->isSuccessful() && $request->routeIs('public.share.show');
            $response->headers->set(
                'Content-Security-Policy',
                implode('; ', $this->appPolicy($appShell, $publicShare, $appShell !== null && $request->routeIs('explore', 'gallery.index')))
            );
        }

        return $response;
    }

    /**
     * Defence-in-depth CSP for the authenticated application shell.
     *
     * @return list<string>
     */
    private function appPolicy(?string $shell, bool $publicShare, bool $streetMaps): array
    {
        $appShell = $shell !== null;
        $classicShell = $shell === 'classic';
        $script = match (true) {
            $shell === 'strict' => "script-src 'self' 'wasm-unsafe-eval' ".ThemeBootstrap::cspHash(),
            $classicShell => "script-src 'self' 'unsafe-eval' ".ThemeBootstrap::cspHash(),
            $publicShare => "script-src 'self' 'wasm-unsafe-eval'",
            default => "script-src 'self'",
        };

        return [
            "default-src 'self'",
            "base-uri 'none'",
            // blob: so the in-app PDF viewer can render a file (an
            // <object> pointing at a client-generated blob: URL); no remote
            // plugin content is allowed.
            $classicShell ? 'object-src blob:' : "object-src 'none'",
            "frame-ancestors 'none'",
            "form-action 'self'",
            $script,
            "script-src-attr 'none'",
            "style-src 'self' 'unsafe-inline'",
            // App content is same-origin (encrypted /raw blobs -> blob: URLs,
            // avatars, QR as data:). Explore and Gallery load street tiles.
            "img-src 'self' data: blob:".($streetMaps ? ' https://tile.openstreetmap.org' : ''),
            "font-src 'self' data:",
            // blob: for client-decrypted video/audio; no remote media origin.
            "media-src 'self' blob:",
            "connect-src 'self'".($streetMaps ? ' https://photon.komoot.io/api/' : ''),
            // The gallery's duplicate scan runs its O(n^2) comparison in a
            // same-origin Web Worker (bundled by Vite); allow only 'self'.
            $appShell ? "worker-src 'self'" : "worker-src 'none'",
            // blob: so the in-app PDF viewer works: some browsers render an
            // <object>/<embed> PDF through an internal frame from a
            // client-generated blob: URL.
            $classicShell ? "frame-src 'self' blob:" : ($publicShare ? 'frame-src blob:' : "frame-src 'none'"),
        ];
    }
}
