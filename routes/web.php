<?php

use App\Http\Controllers\ManifestController;
use App\Http\Controllers\ProductController;
use Illuminate\Support\Facades\Route;

Route::get('manifest.json', ManifestController::class);

Route::get('/', function () {
    return redirect(route('filament.admin.pages.home-dashboard', [], false));
});

Route::prefix(trim((string) config('cenowiec.panel_path'), '/').'/products')->name('filament.admin.resources.products.')
    ->middleware('auth')
    ->group(function () {
        Route::post('/{product}/fetch', [ProductController::class, 'fetch'])
            ->name('fetch');
    });
