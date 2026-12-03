<?php

namespace App\Notifications;

use App\Models\Product;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification as DatabaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class AddUrlFailedNotification extends Notification
{
    use Queueable;

    public function __construct(public Product $product, public string $url) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'product_id' => $this->product->getKey(),
            'url' => $this->url,
        ];
    }

    public function toDatabase($notifiable): array
    {
        return \App\Services\Localization\UiNotification::localized(fn () => $this->databaseData($notifiable));
    }

    protected function databaseData($notifiable): array
    {
        return DatabaseNotification::make()
            ->title(__('Unable to add URL to :product', ['product' => Str::limit($this->product->title, 60)]))
            ->body(__('The page :url has no price or does not match a store.', ['url' => Str::limit($this->url, 200)]))
            ->status('warning')
            ->actions([
                Action::make('view')
                    ->url(parse_url($this->product->view_url, PHP_URL_PATH))
                    ->label(__('View product')),
            ])
            ->getDatabaseMessage();
    }
}
