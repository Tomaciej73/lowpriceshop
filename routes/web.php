<?php

use App\Http\Controllers\ManifestController;
use App\Http\Controllers\PersonalAiController;
use App\Http\Controllers\ProductController;
use App\Http\Middleware\PrivatePanelResponse;
use App\Http\Middleware\RequireActiveAccount;
use Illuminate\Support\Facades\Route;

Route::get('manifest.json', ManifestController::class)->withoutMiddleware('web');

Route::view('/', 'welcome')->middleware(PrivatePanelResponse::class)->name('home');

Route::prefix(trim((string) config('cenowiec.panel_path'), '/').'/personal-ai')
    ->name('personal-ai.')
    ->middleware(['auth', RequireActiveAccount::class, PrivatePanelResponse::class])
    ->group(function (): void {
        Route::post('/key', [PersonalAiController::class, 'saveKey'])->name('key.save');
        Route::delete('/key', [PersonalAiController::class, 'removeKey'])->name('key.remove');
        Route::post('/chatgpt/connect', [PersonalAiController::class, 'connectPlan'])->name('plan.connect');
        Route::get('/chatgpt/callback', [PersonalAiController::class, 'completePlan'])->name('plan.callback')->block(30, 5);
        Route::post('/chatgpt/model', [PersonalAiController::class, 'selectPlanModel'])->name('plan.model');
        Route::delete('/chatgpt', [PersonalAiController::class, 'disconnectPlan'])->name('plan.disconnect');
    });

Route::prefix(trim((string) config('cenowiec.panel_path'), '/').'/products')->name('filament.admin.resources.products.')
    ->middleware(['auth', RequireActiveAccount::class])
    ->group(function () {
        Route::post('/{product}/fetch', [ProductController::class, 'fetch'])
            ->name('fetch');
    });
