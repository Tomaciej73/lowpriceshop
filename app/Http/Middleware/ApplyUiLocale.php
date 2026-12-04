<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Localization\UiLocale;

class ApplyUiLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(UiLocale::preference());

        return $next($request);
    }
}
