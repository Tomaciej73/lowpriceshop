<?php

namespace App\Jobs;

use App\Models\Product;
use App\Models\ProductSource;
use App\Services\Ai\PersonalAiSearch;
use App\Services\CurrencyConverter;
use App\Services\SearchPreferences;
use App\Services\SearchService;
use Exception;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class CacheSearchResults implements ShouldBeUnique, ShouldQueue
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

    public ?string $personalAiRevision = null;

    public ?string $personalAiRunId = null;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $searchQuery, public ?int $productSourceId = null, ?int $productId = null)
    {
        $this->userId = auth()->id();
        $this->productId = $productId;
        $this->searchPreferences = SearchPreferences::forUser($this->userId)->toArray();
        if ($productSourceId === null && $this->userId !== null) {
            $connection = app(PersonalAiSearch::class)->active(auth()->user());
            if ($connection !== null) {
                $this->personalAiRevision = $connection->revision;
                $this->personalAiRunId = (string) Str::uuid();
            }
        }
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
            ->withBroaderCoverage()
            ->withPersonalAi($this->personalAiRevision, $this->personalAiRunId)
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
            if ($product !== null) {
                $this->saveProductSearch($product);
            }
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

    private function saveProductSearch(Product $product): void
    {
        $offers = $this->searchService->getResults()->whereStrict('verified_offer', true)
            ->map(fn (array $offer): array => Arr::only($offer, [
                'url', 'title', 'price', 'price_currency', 'availability', 'verified_at', 'product_identity',
            ]))->values()->all();
        $leads = array_map(fn (array $lead): array => Arr::only($lead, [
            'url', 'title', 'kind', 'reason', 'price', 'currency', 'availability', 'checked_at', 'product_identity',
        ]), $this->searchService->getCachedLeads());
        if ($offers === [] && $leads === [] && $this->searchService->hasProviderFailure()) {
            return;
        }

        $product->withPriceHistoryLock(function (Product $locked) use ($offers, $leads): void {
            if ($locked->user_id !== $this->userId) {
                return;
            }
            $locked->offerSearches()->create([
                'user_id' => $this->userId,
                'query' => $this->searchQuery,
                'offers' => $offers,
                'leads' => $leads,
            ]);
            $keep = $locked->offerSearches()->where('user_id', $this->userId)->latest('id')
                ->limit(max(1, (int) config('search_offers.saved_searches_per_product')))->pluck('id');
            $locked->offerSearches()->where('user_id', $this->userId)->whereNotIn('id', $keep)->delete();
        });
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
