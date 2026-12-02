<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireAdministrator
{
    public function handle(Request $request, Closure $next): Response
    {
        // API resource middleware can run before the handler's auth:sanctum.
        $user = $request->user() ?? $request->user('sanctum');
        if ($user === null) {
            throw new AuthenticationException;
        }

        abort_unless($user->isAdmin(), 403);

        return $next($request);
    }
}
