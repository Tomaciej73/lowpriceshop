<?php

namespace App\Jobs;

use App\Models\Product;
use App\Models\Url;
use App\Notifications\ScrapeFailNotification;
use App\Services\PriceFetcherService;
use App\Settings\AppSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Sleep;

class UpdateProductPricesJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public $timeout = PriceFetcherService::JOB_TIMEOUT;

    public function __construct(public Product $product, public bool $logging) {}

    public function handle(): void
    {
        if ($this->logging) {
            logger()->info("Rozpoczynam pobieranie ceny dla: '{$this->product->title}'", [
                'product_id' => $this->product->id,
            ]);
        }

        $failedUrls = $this->product->updatePrices();
        $successful = $failedUrls->isEmpty();

        if ($this->logging && $successful) {
            logger()->info("Pomyślnie zakończono pobieranie ceny produktu: '{$this->product->title}'", [
                'product_id' => $this->product->id,
            ]);
        } elseif ($this->logging) {
            $failures = $failedUrls->map(fn (Url $url): array => [
                'url_id' => $url->id,
                'host' => Url::normalizeHost((string) parse_url($url->url ?? '', PHP_URL_HOST)),
                'reason' => $url->last_check_reason?->value,
                'description' => $url->last_check_reason?->label('pl'),
            ]);
            $details = $failures->whereNotNull('description')
                ->map(fn (array $failure): string => $failure['host'].' - '.$failure['description'])
                ->unique()->implode(', ');
            $message = "Nie udało się odczytać wszystkich ofert produktu „{$this->product->title}”.";
            logger()->warning($details === '' ? $message : "$message $details.", [
                'product_id' => $this->product->id,
                'failed_offers' => $failures->all(),
            ]);
        }

        if (! $successful) {
            $this->handleFailures($failedUrls);
        }

        Sleep::for(AppSettings::new()->sleep_seconds_between_scrape)->seconds();
    }

    /**
     * Schedule delayed retries for previously recognized stores. Pending offers
     * are checked on the regular schedule without retry notifications.
     *
     * @param  Collection<int, Url>  $failedUrls
     */
    protected function handleFailures(Collection $failedUrls): void
    {
        $failedUrls = $failedUrls->filter(fn (Url $url): bool => $url->store_id !== null);
        if ($failedUrls->isEmpty()) {
            return;
        }

        $settings = AppSettings::new();

        if ($settings->scrape_retry_max_attempts < 2) {
            $this->product->user?->notify(new ScrapeFailNotification($this->product));

            return;
        }

        $delay = now()->addMinutes($settings->scrape_retry_delay_minutes);

        $failedUrls->each(
            fn (Url $url) => RetryUrlPriceJob::dispatch($url, 2)->delay($delay)
        );
    }
}
