<?php

namespace App\Listeners;

use App\Events\AvailabilityChangedEvent;
use App\Services\StockAlertBatch;

class AvailabilityChangedListener
{
    public function handle(AvailabilityChangedEvent $event): void
    {
        // Only notify when an item becomes purchasable again.
        if (! $event->isBackInStock()) {
            return;
        }

        $url = $event->url;

        if ($event->stockAlerts !== null) {
            $event->stockAlerts->add($url);
            return;
        }

        if ($product = $url->product) {
            $alert = new StockAlertBatch($product);
            $alert->add($url);
            $alert->send();
        }
    }
}
