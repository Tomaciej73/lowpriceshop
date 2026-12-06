<?php

namespace App\Http\Controllers;

use App\Filament\Pages\AppSettingsPage;
use App\Services\Ai\ChatGptPlan;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ChatGptPlanController
{
    private const SESSION_KEY = 'chatgpt-plan.authorization';

    public function connect(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $this->authorizeLocalRequest($request, $plan);

        $callback = rtrim((string) config('app.url'), '/').route('chatgpt-plan.callback', absolute: false);
        [$authorizationUrl, $transaction] = $plan->begin($request->user(), $callback);
        $request->session()->put(self::SESSION_KEY, $transaction);

        return redirect()->away($authorizationUrl);
    }

    public function callback(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $this->authorizeLocalRequest($request, $plan);

        try {
            $plan->complete(
                $request->user(),
                (array) $request->session()->pull(self::SESSION_KEY),
                $request->query(),
            );
            Notification::make()->title(__('ChatGPT plan connected'))->success()->send();
        } catch (Throwable $error) {
            Log::warning('Nie udało się połączyć planu ChatGPT.', [
                'event' => 'chatgpt_plan.connect_failed',
                'actor_id' => $request->user()->getKey(),
                'error_type' => $error::class,
            ]);
            Notification::make()->title(__('Could not connect the ChatGPT plan'))->warning()->send();
        }

        return redirect(AppSettingsPage::getUrl(panel: 'admin'));
    }

    private function authorizeLocalRequest(Request $request, ChatGptPlan $plan): void
    {
        abort_unless($plan->allows($request->user())
            && $request->getSchemeAndHttpHost() === rtrim((string) config('app.url'), '/'), 403);
    }
}
