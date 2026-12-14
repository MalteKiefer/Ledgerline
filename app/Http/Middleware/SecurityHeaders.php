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
 * 'unsafe-eval' is required by Alpine.js (it evaluates x-* expressions via the
 * Function constructor). No inline <script> or inline event handlers are
 * emitted anywhere in the app, so script-src omits 'unsafe-inline'. This is a
 * defence-in-depth policy for the application shell only: script-src still
 * forbids loading scripts from other origins, and the real untrusted-content
 * surface — email bodies — renders in separate sandboxed iframes with their
 * own strict, script-less CSP.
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
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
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
            $authPage = $request->routeIs('login', 'register', 'password.request', 'password.reset',
                'password.confirm', 'verification.notice', 'two-factor.login', 'invite.show');
            $response->headers->set(
                'Content-Security-Policy',
                implode('; ', $this->appPolicy($request->routeIs('explore'), $request->routeIs('gallery.index'), $authPage))
            );
        }

        return $response;
    }

    /**
     * Defence-in-depth CSP for the authenticated application shell.
     *
     * @return list<string>
     */
    private function appPolicy(bool $explore, bool $gallery, bool $authPage): array
    {
        return [
            "default-src 'self'",
            "base-uri 'none'",
            // blob: so the in-app PDF viewer can render a file (an
            // <object> pointing at a client-generated blob: URL); no remote
            // plugin content is allowed.
            $authPage ? "object-src 'none'" : 'object-src blob:',
            "frame-ancestors 'none'",
            "form-action 'self'",
            // The only inline script is the theme bootstrap (allowed via its
            // exact hash), so 'unsafe-inline' stays dropped. 'unsafe-eval'
            // remains because stock Alpine evaluates x-* expressions via the
            // Function constructor; cross-origin scripts stay forbidden.
            $authPage ? "script-src 'self'" : "script-src 'self' 'unsafe-eval' ".ThemeBootstrap::cspHash(),
            "style-src 'self' 'unsafe-inline'",
            // App content is same-origin (encrypted /raw blobs -> blob: URLs,
            // avatars, QR as data:). Explore and Gallery load street tiles.
            "img-src 'self' data: blob:".(($explore || $gallery) ? ' https://tile.openstreetmap.org' : ''),
            "font-src 'self' data:",
            // blob: for client-decrypted video/audio; no remote media origin.
            "media-src 'self' blob:",
            "connect-src 'self'".(($explore || $gallery) ? ' https://photon.komoot.io/api/' : ''),
            // The gallery's duplicate scan runs its O(n^2) comparison in a
            // same-origin Web Worker (bundled by Vite); allow only 'self'.
            "worker-src 'self'",
            // blob: so the in-app PDF viewer works: some browsers render an
            // <object>/<embed> PDF through an internal frame from a
            // client-generated blob: URL.
            "frame-src 'self' blob:",
        ];
    }
}
