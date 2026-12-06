<?php

use App\Http\Controllers\AiOAuthSettingsController;
use App\Http\Controllers\ChatGptPlanTransferController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\PersonalAiController;
use App\Http\Controllers\ProductController;
use App\Http\Middleware\PrivatePanelResponse;
use App\Http\Middleware\RequireActiveAccount;
use App\Services\Ai\AiOAuthConfiguration;
use App\Services\Ai\PersonalAiOAuth;
use Illuminate\Support\Facades\Route;

Route::get('manifest.json', ManifestController::class)->withoutMiddleware('web');

Route::view('/', 'welcome')->middleware(PrivatePanelResponse::class)->name('home');

Route::prefix(trim((string) config('cenowiec.panel_path'), '/').'/ai-oauth/{provider}')
    ->name('ai-oauth.')
    ->middleware(['auth', RequireActiveAccount::class, PrivatePanelResponse::class])
    ->where(['provider' => implode('|', AiOAuthConfiguration::PROVIDERS)])
    ->group(function (): void {
        Route::post('/save', [AiOAuthSettingsController::class, 'save'])->name('save');
        Route::post('/test', [AiOAuthSettingsController::class, 'test'])->name('test');
    });

Route::prefix(trim((string) config('cenowiec.panel_path'), '/').'/personal-ai')
    ->name('personal-ai.')
    ->middleware(['auth', RequireActiveAccount::class, PrivatePanelResponse::class])
    ->group(function (): void {
        Route::post('/method', [PersonalAiController::class, 'selectMethod'])->name('method.save');
        Route::post('/method/test', [PersonalAiController::class, 'testMethod'])->name('method.test');
        Route::post('/key', [PersonalAiController::class, 'saveKey'])->name('key.save');
        Route::delete('/key', [PersonalAiController::class, 'removeKey'])->name('key.remove');
        Route::post('/chatgpt/connect', [PersonalAiController::class, 'connectPlan'])->name('plan.connect');
        Route::get('/chatgpt/callback', [PersonalAiController::class, 'completePlan'])->name('plan.callback')->block(120, 5);
        Route::post('/chatgpt/model', [PersonalAiController::class, 'selectPlanModel'])->name('plan.model');
        Route::delete('/chatgpt', [PersonalAiController::class, 'disconnectPlan'])->name('plan.disconnect');
        Route::prefix('/chatgpt/transfer')->name('plan.transfer.')->group(function (): void {
            Route::post('/key', [ChatGptPlanTransferController::class, 'key'])->name('key');
            Route::post('/export', [ChatGptPlanTransferController::class, 'export'])->name('export');
            Route::post('/import', [ChatGptPlanTransferController::class, 'import'])->name('import');
        });
        Route::prefix('/oauth/{provider}')->where(['provider' => implode('|', array_keys(PersonalAiOAuth::CONNECTIONS))])->name('oauth.')
            ->group(function (): void {
                Route::post('/connect', [PersonalAiController::class, 'connectOAuth'])->name('connect');
                Route::get('/callback', [PersonalAiController::class, 'completeOAuth'])->name('callback')->block(120, 5);
                Route::post('/model', [PersonalAiController::class, 'selectOAuthModel'])->name('model');
                Route::delete('/', [PersonalAiController::class, 'disconnectOAuth'])->name('disconnect');
            });
    });

Route::prefix(trim((string) config('cenowiec.panel_path'), '/').'/products')->name('filament.admin.resources.products.')
    ->middleware(['auth', RequireActiveAccount::class])
    ->group(function () {
        Route::post('/{product}/fetch', [ProductController::class, 'fetch'])
            ->name('fetch');
    });
