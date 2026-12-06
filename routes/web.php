<?php

use App\Http\Controllers\ChatGptPlanController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\ProductController;
use App\Http\Middleware\PrivatePanelResponse;
use App\Http\Middleware\RequireActiveAccount;
use Illuminate\Support\Facades\Route;

Route::get('manifest.json', ManifestController::class)->withoutMiddleware('web');

Route::view('/', 'welcome')->middleware(PrivatePanelResponse::class)->name('home');

Route::prefix('auth/chatgpt-plan')->name('chatgpt-plan.')
    ->middleware(['auth', RequireActiveAccount::class, PrivatePanelResponse::class])
    ->group(function () {
        Route::get('/connect', [ChatGptPlanController::class, 'connect'])->name('connect');
        Route::get('/callback', [ChatGptPlanController::class, 'callback'])->name('callback');
    });

Route::prefix(trim((string) config('cenowiec.panel_path'), '/').'/products')->name('filament.admin.resources.products.')
    ->middleware(['auth', RequireActiveAccount::class])
    ->group(function () {
        Route::post('/{product}/fetch', [ProductController::class, 'fetch'])
            ->name('fetch');
    });
