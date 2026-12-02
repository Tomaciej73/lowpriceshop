<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApplyUiLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('ui_locale', config('app.locale'));
        app()->setLocale(in_array($locale, ['pl', 'en'], true) ? $locale : config('app.locale'));

        return $next($request);
    }
}
