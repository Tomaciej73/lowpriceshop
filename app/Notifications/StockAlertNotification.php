<?php

namespace App\Notifications;

use App\Models\Product;
use App\Models\Url;
use App\Models\User;
use App\Notifications\Messages\DiscordProductMessage;
use App\Notifications\Messages\GenericNotificationMessage;
use App\Services\Helpers\NotificationsHelper;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification as DatabaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use NotificationChannels\Pushover\PushoverMessage;

/**
 * Notifies a user that a product they track is back in stock.
 *
 * Reuses every notification channel configured for price alerts (mail,
 * database, Pushover, Gotify, Apprise, Telegram, Discord, ntfy).
 */
class StockAlertNotification extends Notification
{
    protected ?Product $product;

    protected bool $isTest = false;

    /** @param list<Url> $additionalListings */
    public function __construct(protected Url $url, protected array $additionalListings = [])
    {
        $this->product = $url->product;
    }

    /**
     * Mark as a test so the title makes it clear the stock status did not change.
     */
    public function asTest(): static
    {
        $this->isTest = true;

        return $this;
    }

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return NotificationsHelper::getEnabledChannels($notifiable)
            ->push('database')
            ->toArray();
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->theme('cenowiec')
            ->subject($this->getTitle())
            ->markdown('mail.stock-change-notification', [...$this->toArray($notifiable), 'mailTheme' => \App\Services\Mail\MailAppearance::forUser($notifiable)]);
    }

    public function toDatabase($notifiable): array
    {
        return \App\Services\Localization\UiNotification::localized(fn () => $this->databaseData($notifiable));
    }

    protected function databaseData($notifiable): array
    {
        $actions = [
            Action::make('view')
                ->url(parse_url($this->url->product_url, PHP_URL_PATH), false)
                ->label(__('View product')),
        ];
        if ($this->additionalListings === []) {
            $actions[] = Action::make('buy')->url($this->url->buy_url, true)->label(__('Buy'));
        }

        return DatabaseNotification::make()
            ->title($this->getTitle())
            ->body(e($this->getSummary()))
            ->status('success')
            ->actions($actions)
            ->getDatabaseMessage();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->getTitle(),
            'summary' => $this->getSummary(),
            'buyUrl' => $this->url->buy_url,
            'buyText' => __('Buy now from :store', ['store' => $this->url->offerStoreName()]),
            'storeName' => $this->url->offerStoreName(),
            'offers' => array_map(fn (Url $listing): array => [
                'label' => collect([$listing->offerStoreName(), $listing->variantLabel()])->filter()->implode(' · '),
                'url' => $listing->buy_url,
            ], [$this->url, ...$this->additionalListings]),
            'productUrl' => $this->getUrl(),
            'productName' => Str::limit(($this->product->title ?? 'Unknown product'), 100),
            'imgUrl' => $this->product?->absoluteImageUrl(),
        ];
    }

    public function toPushover($notifiable)
    {
        return PushoverMessage::create($this->getSummary())
            ->title($this->getTitle())
            ->url($this->getActionUrl(), __('View product'));
    }

    public function toGotify($notifiable)
    {
        return $this->genericMessage();
    }

    public function toApprise($notifiable)
    {
        return $this->genericMessage();
    }

    public function toTelegram($notifiable)
    {
        return $this->genericMessage();
    }

    public function toDiscord($notifiable): DiscordProductMessage
    {
        $message = $this->additionalListings === []
            ? DiscordProductMessage::forStockAlert($this->url, $notifiable instanceof User ? $notifiable : null)
            : (new DiscordProductMessage(DiscordProductMessage::escapeMarkdown($this->getSummary())))
                ->title(__('Back in stock'))->url($this->getUrl());

        return $this->isTest ? $message->asTest() : $message;
    }

    public function toNtfy($notifiable)
    {
        return $this->genericMessage();
    }

    protected function genericMessage(): GenericNotificationMessage
    {
        return GenericNotificationMessage::create($this->getSummary())
            ->title($this->getTitle())
            ->url($this->getActionUrl())
            ->priority(5);
    }

    protected function getTitle(): string
    {
        return ($this->isTest ? __('Test').': ' : '').__('Back in stock: :product', ['product' => $this->url->product_name_short]);
    }

    protected function getSummary(): string
    {
        if ($this->additionalListings !== []) {
            $stores = array_unique(array_map(
                fn (Url $listing): string => $listing->offerStoreName(),
                [$this->url, ...$this->additionalListings],
            ));

            return __(':product is back in stock at :stores', [
                'product' => $this->url->product_name_short,
                'stores' => implode(', ', $stores),
            ]);
        }

        return __(':store has :product back in stock', [
            'product' => $this->url->product_name_short,
            'store' => $this->url->offerStoreName(),
        ]);
    }

    private function getActionUrl(): string
    {
        return $this->additionalListings === [] ? $this->url->buy_url : $this->getUrl();
    }

    /**
     * The full URL of the product page. An email client cannot open a relative link.
     */
    protected function getUrl(): string
    {
        return url($this->url->product_url);
    }
}
