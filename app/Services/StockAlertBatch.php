<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Url;
use App\Notifications\StockAlertNotification;
use Throwable;

class StockAlertBatch
{
    /** @var array<int, true> */
    private array $listingIds = [];

    public function __construct(private Product $product) {}

    public function add(Url $listing): void
    {
        if ($listing->product_id === $this->product->getKey()) {
            $this->listingIds[$listing->getKey()] = true;
        }
    }

    public function sendAfterCommit(): void
    {
        $this->product->getConnection()->afterCommit($this->send(...));
    }

    public function send(): void
    {
        if ($this->listingIds === []) {
            return;
        }

        $ids = array_keys($this->listingIds);
        $this->listingIds = [];
        $product = $this->product->fresh('user');
        if (! $product?->user || $product->user_id !== $this->product->user_id) {
            return;
        }

        $listings = $product->availabilityAlertUrls()
            ->whereKey($ids)
            ->with(['store', 'product'])
            ->orderBy('id')
            ->get()
            ->reject(fn (Url $listing): bool => $listing->getAvailabilityStatus()?->isUnavailable() === true)
            ->values();
        $first = $listings->shift();
        if ($first === null) {
            return;
        }

        try {
            $product->user->notify(new StockAlertNotification($first, $listings->all()));
        } catch (Throwable $error) {
            logger()->error('Nie udało się wysłać powiadomienia o dostępności.', [
                'product_id' => $product->getKey(),
                'url_ids' => $ids,
                'error_type' => $error::class,
            ]);
        }
    }
}
