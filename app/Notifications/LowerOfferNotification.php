<?php

namespace App\Notifications;

use App\Models\Price;
use App\Models\Url;
use App\Notifications\Messages\DiscordProductMessage;

/** One alert for a newly discovered best offer, rather than one per imported row. */
class LowerOfferNotification extends PriceAlertNotification
{
    public function __construct(Url $url, Price $price, protected string $previousBest, protected string $previousStore)
    {
        parent::__construct($url, price: $price);
    }

    protected function getTitle(): string
    {
        return __('A cheaper offer was found: :product (:price)', [
            'product' => $this->url->product_name_short, 'price' => $this->getPriceFormatted(),
        ]);
    }

    protected function getSummary(): string
    {
        $summary = __(':store offers :product for :price. Previous best offer: :previous at :previous_store.', [
            'store' => $this->url->store_name, 'product' => $this->url->product_name_short,
            'price' => $this->getPriceFormatted(), 'previous' => $this->previousBest, 'previous_store' => $this->previousStore,
        ]);
        if ($breakdown = $this->getPriceBreakdown()) {
            $summary .= "\n".$breakdown;
        }
        return $summary;
    }

    protected function getDatabaseBody(): string
    {
        return nl2br(e($this->getSummary()), false);
    }

    protected function getUrl(): string
    {
        return url($this->url->product_url);
    }

    public function toDiscord($notifiable): DiscordProductMessage
    {
        $message = DiscordProductMessage::forPriceAlert($this->url, $this->price);
        $message->title($this->getTitle())->content($this->getSummary());
        $message->field(__('Previous best offer'), $this->previousBest.' ('.$this->previousStore.')');
        return $message;
    }
}
