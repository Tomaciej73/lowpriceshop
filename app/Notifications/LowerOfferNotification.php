<?php

namespace App\Notifications;

use App\Models\Price;
use App\Models\Url;
use App\Models\User;
use App\Notifications\Messages\DiscordProductMessage;

/** One alert for a newly discovered best offer, rather than one per imported row. */
class LowerOfferNotification extends PriceAlertNotification
{
    public function __construct(Url $url, Price $price, protected string $previousBest, protected string $previousStore)
    {
        parent::__construct($url, price: $price);
    }

    protected function getTitle(?object $notifiable = null): string
    {
        return __('A cheaper offer was found: :product (:price)', [
            'product' => $this->url->product_name_short, 'price' => $this->getPriceFormatted($notifiable),
        ]);
    }

    protected function getSummary(?object $notifiable = null): string
    {
        $summary = __(':store offers :product for :price. Previous best offer: :previous at :previous_store.', [
            'store' => $this->url->store_name, 'product' => $this->url->product_name_short,
            'price' => $this->getPriceFormatted($notifiable), 'previous' => $this->previousBest, 'previous_store' => $this->previousStore,
        ]);
        if ($breakdown = $this->getPriceBreakdown()) {
            $summary .= "\n".$breakdown;
        }
        return $summary;
    }

    protected function getDatabaseBody(?object $notifiable = null): string
    {
        return nl2br(e($this->getSummaryWithTarget($notifiable)), false);
    }

    protected function getUrl(): string
    {
        return url($this->url->product_url);
    }

    public function toDiscord($notifiable): DiscordProductMessage
    {
        $message = DiscordProductMessage::forPriceAlert($this->url, $this->price, $notifiable instanceof User ? $notifiable : null);
        $message->title($this->getTitle($notifiable))->content($this->getSummary($notifiable));
        $message->field(__('Previous best offer'), $this->previousBest.' ('.$this->previousStore.')');
        return $message;
    }
}
