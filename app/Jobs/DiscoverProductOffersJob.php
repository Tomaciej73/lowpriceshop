<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\ProductOfferMonitor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class DiscoverProductOffersJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 1;
    public bool $failOnTimeout = true;
    public int $timeout;

    public function __construct(public int $productId, public bool $force = false)
    {
        $this->timeout = max(1, (int) config('product_discovery.timeout_seconds'));
        $this->onQueue(config('product_discovery.queue'));
    }

    public function uniqueId(): string { return (string) $this->productId; }
    public function uniqueFor(): int { return $this->timeout + 60; }
    public function middleware(): array
    {
        return [(new WithoutOverlapping('product-discovery:'.$this->productId))->expireAfter($this->timeout + 60)->dontRelease()];
    }

    public function handle(ProductOfferMonitor $monitor): void
    {
        $product = Product::find($this->productId);
        if ($product) { $monitor->run($product, $this->force); }
    }

    public function failed(?Throwable $error): void
    {
        if ($product = Product::find($this->productId)) {
            $product->forceFill(['last_discovery_status' => 'failed', 'last_discovery_at' => now(),
                'next_discovery_at' => now()->addSeconds(ProductOfferMonitor::interval($product))])->saveQuietly();
            logger()->error('Nie zakończono automatycznego wyszukiwania ofert produktu.', [
                'event' => 'product.discovery.failed', 'product_id' => $product->id, 'actor_id' => $product->user_id, 'error_type' => $error ? $error::class : null,
            ]);
        }
    }
}
