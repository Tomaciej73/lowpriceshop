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
        $locale = $request->session()->get('ui_locale', $request->user()?->preferredLocale() ?? config('app.locale'));
        app()->setLocale(UiLocale::valid($locale) ? $locale : config('app.locale'));

        return $next($request);
    }
}
