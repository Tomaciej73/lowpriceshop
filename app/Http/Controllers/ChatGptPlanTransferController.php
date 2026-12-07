<?php

namespace App\Http\Controllers;

use App\Exceptions\AiConnectionFailure;
use App\Filament\Pages\PersonalAiSettingsPage;
use App\Services\Ai\ChatGptPlanTransfer;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ChatGptPlanTransferController
{
    public function __construct(private ChatGptPlanTransfer $transfer) {}

    public function key(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->transfer->canTransferInBrowser($user, $request->getSchemeAndHttpHost()), 403);
        try {
            $this->transfer->createPublicKey($user);
        } catch (Throwable $failure) {
            AiConnectionFailure::from($failure, 'transfer_key')->writeLog('chatgpt', 'plan', actorId: $user->getKey());
            Notification::make()->title(__('Could not generate the ChatGPT transfer key'))->warning()->send();
        }

        return $this->settings();
    }

    public function export(Request $request): RedirectResponse|StreamedResponse
    {
        $user = $request->user();
        abort_unless($this->transfer->canTransferInBrowser($user, $request->getSchemeAndHttpHost()), 403);
        $data = $request->validateWithBag('chatgptTransfer', ['recipient_key' => ['required', 'string', 'max:128']]);

        try {
            $payload = $this->transfer->export($user, $data['recipient_key']);

            return response()->streamDownload(static fn () => print $payload, 'cenowiec-chatgpt.txt', [
                'Content-Type' => 'application/octet-stream',
            ]);
        } catch (Throwable $failure) {
            AiConnectionFailure::from($failure, 'transfer_export')->writeLog('chatgpt', 'plan', actorId: $user->getKey());
            Notification::make()->title(__('Check the recipient key and reconnect the local ChatGPT account if needed.'))->warning()->send();

            return $this->settings();
        }
    }

    public function import(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->transfer->canTransferInBrowser($user, $request->getSchemeAndHttpHost()), 403);
        $request->validateWithBag('chatgptTransfer', ['transfer_file' => ['required', 'file', 'max:'.config('chatgpt_plan.transfer_max_kib')]]);

        try {
            $this->transfer->import($user, $request->file('transfer_file')->getContent());
            Notification::make()->title(__('ChatGPT plan connected'))->success()->send();
        } catch (Throwable $failure) {
            AiConnectionFailure::from($failure, 'transfer_import')->writeLog('chatgpt', 'plan', actorId: $user->getKey());
            Notification::make()->title(__('Could not import the ChatGPT file. Check the recipient key and the validity of the local connection.'))->warning()->send();
        }

        return $this->settings();
    }

    private function settings(): RedirectResponse
    {
        return redirect(PersonalAiSettingsPage::getUrl(panel: 'admin').'#chatgpt-transfer');
    }
}
