<?php

namespace App\Http\Controllers;

use App\Support\BrandAssets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ManifestController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $name = config('app.name');
        $locale = config()->string('app.locale');
        $domain = parse_url($request->url(), PHP_URL_HOST);
        $iconUrl = BrandAssets::url('images/icon.png');

        return new JsonResponse([
            'id' => Str::slug(str_replace('.', '-', $domain)),
            'theme_color' => config('cenowiec.theme_color'),
            'background_color' => config('cenowiec.background_color'),
            'icons' => [
                ['purpose' => 'maskable', 'sizes' => '512x512', 'src' => $iconUrl, 'type' => 'image/png'],
                ['purpose' => 'any', 'sizes' => '512x512', 'src' => $iconUrl, 'type' => 'image/png'],
            ],
            'orientation' => 'any',
            'display' => 'standalone',
            'dir' => 'auto',
            'lang' => $locale,
            'name' => $name,
            'short_name' => $name,
            'description' => __('Price tracking app', [], $locale),
            'start_url' => route('filament.admin.pages.home-dashboard', [], false),
        ], headers: [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
