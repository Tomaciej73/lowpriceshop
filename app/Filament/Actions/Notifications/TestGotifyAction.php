<?php

namespace App\Filament\Actions\Notifications;

use App\Notifications\Channels\GotifyChannel;
use Closure;
use Exception;
use Filament\Forms\Components\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\RequestException;

class TestGotifyAction extends Action
{
    public Closure $settingsCallback;

    public static function getDefaultName(): ?string
    {
        return 'gotify_tesst';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Test'));

        $this->successNotificationTitle(__('Test notification sent successfully'));

        $this->failureNotificationTitle(__('Error'));

        $this->icon('heroicon-m-bell');

        $this->color('gray');

        $this->action(fn () => $this->testGotifyNotification());
    }

    public function setSettings(Closure $settingsCallback): self
    {
        $this->settingsCallback = $settingsCallback;

        return $this;
    }

    protected function testGotifyNotification(): void
    {
        $settings = call_user_func($this->settingsCallback);
        $baseUrl = data_get($settings, 'url');
        $token = data_get($settings, 'token');

        if (empty($baseUrl) || empty($token)) {
            Notification::make()
                ->title(__('Error'))
                ->body(__('Please save your Gotify settings first'))
                ->danger()
                ->send();

            return;
        }

        try {
            $response = GotifyChannel::sendRequest(
                GotifyChannel::makeUrl($baseUrl, $token),
                __('Test notification from :app', ['app' => config('app.name')]),
                __('This is a test notification from :app.', ['app' => config('app.name')]),
                url('/')
            );

            $response->throw();
            $this->success();
        } catch (RequestException|Exception $e) {
            Notification::make()
                ->title(__('Failed to send test notification'))
                ->body(__('Error: :message', ['message' => $e->getMessage()]))
                ->danger()
                ->send();
        }
    }
}
