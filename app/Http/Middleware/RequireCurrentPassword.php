<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Gate sensitive operations with a fresh account credential in the body. */
final class RequireCurrentPassword
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->query->has('current_password')) {
            throw ValidationException::withMessages([
                'current_password' => (string) __('validation.current_password'),
            ]);
        }

        $request->validate(['current_password' => ['bail', 'required', 'string', 'max:4096', 'current_password']]);
        ($request->isJson() ? $request->json() : $request->request)->remove('current_password');

        $response = $next($request);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
