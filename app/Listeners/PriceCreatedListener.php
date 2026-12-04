<?php

namespace App\Listeners;

use App\Events\PriceCreatedEvent;
use App\Notifications\PriceAlertNotification;
use Exception;

class PriceCreatedListener
{
    public function __construct() {}

    public function handle(PriceCreatedEvent $event): void
    {
        // Need a product proceed.
        if (! $product = $event->price->product) {
            return;
        }

        // Need a url proceed.
        if (! $url = $event->price->url) {
            return;
        }

        if ($url->getAvailabilityStatus() !== null) {
            return;
        }

        if (! $url->shouldNotifyOnPrice($event->price)) {
            return;
        }

        try {
            // Notify the user if the price changed and the product asks for every change.
            if ($product->shouldNotifyOnPriceChange($event->price)) {
                $previousPrice = (float) $url->previousPrice($event->price)?->price;
                $product->user?->notify(new PriceAlertNotification($url, $previousPrice, $event->price));
                $event->price->update(['notified' => true]);

                return;
            }

            // Notify the user if the price is within the range.
            $previous = $url->previousPrice($event->price);
            if ($previous && (float) $event->price->price < (float) $previous->price
                && $product->shouldNotifyOnPrice($event->price)) {
                $product->user?->notify(new PriceAlertNotification($url, price: $event->price));
                $event->price->update(['notified' => true]);
            }
        } catch (Exception $e) {
            // Log the error.
            logger()->error('Błąd wysyłania alertu cenowego: '.$e->getMessage(), [
                'product' => $product->title,
                'product_id' => $product->getKey(),
                'url' => $event->price->url,
                'url_id' => $event->price->getKey(),
            ]);
        }
    }
}
