<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

/** Keep request bodies and URL credentials out of persisted web sessions. */
final class PrivateSession extends StartSession
{
    public function __construct(SessionManager $manager, Factory $cache)
    {
        parent::__construct($manager, static fn (): Factory => $cache);
    }

    protected function storeCurrentUrl(Request $request, $session): void
    {
        // A query string or a route parameter may be an invite, share or reset token.
        if ($request->getQueryString() === null && $request->route()?->parameterNames() === []) {
            parent::storeCurrentUrl($request, $session);
        }
    }

    protected function saveSession($request): void
    {
        // Also cover package responses that explicitly call withInput().
        $request->session()->forget('_old_input');
        parent::saveSession($request);
    }
}
