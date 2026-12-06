<?php

namespace App\Jobs;

use App\Models\Product;
use App\Models\ProductSource;
use App\Services\CurrencyConverter;
use App\Services\SearchService;
use App\Services\SearchPreferences;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

class CacheSearchResults implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use Queueable;

    /**
     * The number of times the job may be attempted.
     */
    public $tries = 3;

    /**
     * The number of seconds to wait before retrying the job.
     */
    public $backoff = [30, 60, 120];

    /**
     * The number of seconds until the job times out.
     */
    public $timeout = 3600;

    /**
     * How long is the job unique for.
     */
    public function uniqueFor(): int
    {
        return max($this->timeout + 1, (int) config('queue.connections.'.config('queue.default').'.retry_after'));
    }

    /**
     * Search service instance.
     */
    protected SearchService $searchService;

    public ?int $userId = null;
    public ?int $productId = null;
    public array $searchPreferences = [];

    /**
     * Create a new job instance.
     */
    public function __construct(public string $searchQuery, public ?int $productSourceId = null, ?int $productId = null)
    {
        $this->userId = auth()->id();
        $this->productId = $productId;
        $this->searchPreferences = SearchPreferences::forUser($this->userId)->toArray();
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $product = null;
        if ($this->productId !== null) {
            $product = Product::query()->where('user_id', $this->userId)->find($this->productId);
            if ($this->userId === null || ! $product) {
                return;
            }
        }

        $this->searchService = SearchService::new($this->searchQuery)->forUser($this->userId)
            ->forAdditionalStores($product)
            ->usingPreferences($this->searchPreferences !== [] ? new SearchPreferences($this->searchPreferences) : SearchPreferences::forUser($this->userId));

        try {
            // If a product source ID is provided, set it on the search service
            if ($this->productSourceId) {
                $productSource = ProductSource::find($this->productSourceId);

                if ($productSource) {
                    $this->searchService->setProductSource($productSource);
                }
            }

            $this->searchService
                ->log('Job dispatched')
                ->build($this->searchQuery);
            CurrencyConverter::new()->requestMissingRates($this->searchService->getResults()->pluck('price_currency')
                ->concat(collect($this->searchService->getCachedLeads())->pluck('currency')));
        } catch (Exception $e) {
            logger()->error('Nie udało się zapisać wyników wyszukiwania w pamięci podręcznej', [
                'query' => $this->searchQuery,
                'product_source_id' => $this->productSourceId,
                'error' => $e->getMessage(),
            ]);

            $this->fail($e);
        }

    }

    /**
     * Get the unique ID for the job.
     */
    public function uniqueId(): string
    {
        $product = $this->productId === null ? '' : ':product:'.$this->productId;

        return ($this->userId ?? 'public').':'.($this->productSourceId ?? 'all').':'.hash('sha256', $this->searchQuery)
            .':'.(new SearchPreferences($this->searchPreferences))->fingerprint().$product;
    }
}
