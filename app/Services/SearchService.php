<?php

namespace App\Services;

use App\Enums\Icons;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\Store;
use App\Models\UserAiConnection;
use App\Models\Url;
use App\Models\UrlResearch;
use App\Services\Ai\PersonalAiSearch;
use App\Services\Helpers\IntegrationHelper;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Intl\Currencies;
use Throwable;
use App\Services\Localization\UiMessage;

class SearchService
{
    public const string CACHE_KEY = 'search:';

    public const int CACHE_TTL_MINS = 30;

    public const string LOG_KEY = 'log';

    public const int LOG_TTL_MINS = 60; // 1 hour

    public const int DEFAULT_MAX_PAGES = 1;

    public const int DEFAULT_MAX_PRICED_RESULTS = 10;

    private const array OFFER_READ_FAILURES = ['access_denied', 'fetch_timeout', 'fetch_failed', 'unconfirmed_product'];

    public Collection $results;
    public Collection $leads;

    public ?string $searchQuery = null;

    protected ?ProductSource $productSource = null;

    private ?Product $additionalStoresProduct = null;

    private bool $broaderCoverage = false;

    private int $exaReads = 0;

    private array $initialOffer = [];

    private ?string $personalAiRevision = null;

    private ?string $personalAiRunId = null;

    protected bool $useLaravelLog = false;

    protected bool $quiet = false;

    protected ?int $userId;

    protected bool $providerFailed = false;
    public array $providerDiagnostics = [];
    protected ?int $maxPricedResults = null;
    protected ?int $candidateLimit = null;
    protected ?SearchPreferences $searchPreferences = null;
    protected ?string $lookupQuery = null;
    protected ?array $referenceIdentifiers = null;
    protected array $searchIdentity = [];
    protected array $checkedUrls = [];

    public function hasProviderFailure(): bool { return $this->providerFailed; }

    public function withMaxPricedResults(int $maximum): self
    {
        $this->maxPricedResults = max(1, $maximum);
        return $this;
    }

    public function withCandidateLimit(int $maximum): self
    {
        $this->candidateLimit = max(1, $maximum);
        return $this;
    }

    protected array $ignoredExtensions = ['pdf', 'doc', 'xls', 'ppt', 'jpg', 'png', 'jpeg'];

    public function __construct(?string $query = null)
    {
        $this->results = collect();
        $this->leads = collect();
        $this->searchQuery = $query;
        $this->userId = auth()->id();
    }

    public static function new(?string $query = null): self
    {
        return resolve(static::class, ['query' => $query]);
    }

    public function setProductSource(?ProductSource $productSource): self
    {
        $this->productSource = $productSource;

        return $this;
    }

    public function forAdditionalStores(?Product $product): self
    {
        $this->additionalStoresProduct = $product;

        return $this;
    }

    public function withBroaderCoverage(): self
    {
        $this->broaderCoverage = true;

        return $this;
    }

    public function withPersonalAi(?string $revision, ?string $runId): self
    {
        $this->personalAiRevision = $revision;
        $this->personalAiRunId = $runId;

        return $this;
    }

    public function forUser(?int $userId): self
    {
        $this->userId = $userId;
        $this->searchPreferences = null;
        $this->referenceIdentifiers = null;
        $this->lookupQuery = null;

        return $this;
    }

    public function preferences(): SearchPreferences
    {
        return $this->searchPreferences ??= SearchPreferences::forUser($this->userId);
    }

    public function usingPreferences(SearchPreferences $preferences): self
    {
        $this->searchPreferences = $preferences;
        return $this;
    }

    public function build(string $searchQuery): self
    {
        $this->searchQuery = $searchQuery;
        $this->results = collect();
        $this->leads = collect();
        $this->providerFailed = false;
        $this->providerDiagnostics = [];
        $this->referenceIdentifiers = [];
        $this->searchIdentity = [];
        $this->checkedUrls = [];
        $this->exaReads = 0;
        $this->initialOffer = [];
        Cache::forget($this->getCacheKey('urls', $searchQuery));
        logger()->info('Rozpoczęto wyszukiwanie produktu.', ['event' => 'search.started', 'actor_id' => $this->userId, 'source_id' => $this->productSource?->id]);

        $this->logReset();
        $this->log('Starting research for: :query', parameters: ['query' => $searchQuery]);

        try {
            $this->lookupQuery = $searchQuery;
            if (filter_var($searchQuery, FILTER_VALIDATE_URL)) {
                try {
                    $source = $this->getHydratedResultData(['url' => $searchQuery]);
                } catch (Throwable) {
                    $source = ['verified_offer' => false, 'verification_reason' => 'fetch_failed'];
                }
                if (blank($source['title'] ?? null)) {
                    $estimated = app(SearchLeadExtractor::class)->queryFromUrl($searchQuery);
                    if ($estimated === null) {
                        $this->log('Product details could not be read from this URL. Try searching by name.', ['icon' => Icons::Warning->value]);
                        throw new \RuntimeException('Nie udało się odczytać danych produktu z podanego linku.');
                    }
                    $source['title'] = $estimated;
                    $this->log('Product name estimated from the link: :product', parameters: ['product' => $estimated]);
                }
                $this->lookupQuery = SearchOfferVerifier::matchTitle($source);
                $this->referenceIdentifiers = $source['product_identifiers'] ?? [];
                $this->captureSearchIdentity($source);
                if (! empty($source['verified_offer'])) {
                    $this->initialOffer = $source;
                    $this->results->push(['url' => $searchQuery, 'title' => $source['title'], 'thumbnail' => $source['image'] ?? null]);
                } else {
                    $this->checkedUrls[OfferUrl::normalize($searchQuery) ?? $searchQuery] = true;
                    $this->rememberLead(array_merge($source, ['url' => $searchQuery]));
                }
                $this->log('Product identified from the offer link: :product', parameters: ['product' => $this->lookupQuery]);
            }
            Cache::put($this->getCacheKey('lookup_query', $searchQuery), $this->lookupQuery, now()->addMinutes(self::CACHE_TTL_MINS));
            Cache::put($this->getCacheKey('lookup_identifiers', $searchQuery), $this->referenceIdentifiers, now()->addMinutes(self::CACHE_TTL_MINS));
            $builder = $this
                ->setIsComplete(false)
                ->setInProgress(true)
                ->getProductSourceResults();

            // Only call getRawResults() if no specific product source is set
            if (! $this->productSource) {
                $builder->getDiscoveryResults();
                if ($this->preferences()->uses('searxng') && IntegrationHelper::isSearchEnabled()) {
                    $builder->getRawResults();
                }
            }

            $builder
                ->filterResults()
                ->normalizeStructure()
                ->addStores()
                ->hydrateWithScrapedData();

            if (! $this->productSource) {
                $this->searchRelatedQueries();
                $this->searchWithFallback();
                $this->searchWithPersonalAi();
            }

            $this->logCompletion($searchQuery);
        } catch (Throwable $e) {
            $this->providerFailed = true;
            $this->log('Search could not be completed. Please try again.', ['icon' => Icons::Warning->value]);
            logger()->error('Nie udało się zakończyć wyszukiwania produktu.', ['event' => 'search.failed', 'error_type' => $e::class]);
        } finally {
            Cache::put($this->getCacheKey('urls', $searchQuery), $this->results->pluck('url')->filter()->unique()->values()->all(), now()->addMinutes(self::CACHE_TTL_MINS));
            Cache::put($this->getCacheKey('leads', $searchQuery), $this->leads->reject(fn ($lead) => $this->results->contains('url', $lead['url']))->values()->all(), now()->addMinutes(self::CACHE_TTL_MINS));
            $this->setIsComplete(true)->setInProgress(false);
            logger()->info('Zakończono wyszukiwanie produktu. Wyniki: '.$this->results->count().', z ceną: '.$this->results->whereNotNull('price')->count().'.', ['event' => 'search.completed', 'actor_id' => $this->userId, 'results' => $this->results->count(), 'provider_failed' => $this->providerFailed]);
        }

        return $this;
    }

    public function getResults(): Collection
    {
        return $this->results;
    }

    public function getCachedResultUrls(): array
    {
        return Cache::get($this->getCacheKey('urls', (string) $this->searchQuery), []);
    }

    public function getCachedLeads(): array
    {
        return Cache::get($this->getCacheKey('leads', (string) $this->searchQuery), []);
    }

    protected function rememberLead(array $result): void
    {
        $title = (string) ($result['title'] ?? '');
        $url = (string) ($result['url'] ?? '');
        if (! empty($result['is_asset']) || in_array($result['verification_reason'] ?? '', ['excluded_url', 'excluded_or_empty'], true)) { return; }
        $url = OfferUrl::normalize($url) ?? $url;
        $reason = $result['verification_reason'] ?? 'unconfirmed';
        $query = $this->getLookupQuery();
        $quoteForCode = isset($result['discovery_quote'])
            && in_array($reason, ['access_denied', 'fetch_timeout', 'fetch_failed', 'insecure_redirect'], true)
            && (SearchOfferVerifier::isGtin($query) || SearchOfferVerifier::isPartNumberQuery($query));
        if ($this->leads->count() >= max(0, (int) config('search_offers.max_leads', 30))
            || ! app(SearchOfferVerifier::class)->permitsUrl($url)
            || ! $this->preferences()->allowsResult($title, $url)) { return; }
        $matches = $this->matchesIdentity(SearchOfferVerifier::matchTitle($result).' '.($result['snippet'] ?? ''), $result['product_identifiers'] ?? [], data_get($result, 'product_identity.part_number'));
        if (! $matches && ! $quoteForCode) {
            return;
        }
        $lead = [
            'url' => $url, 'title' => $title,
            'snippet' => \Illuminate\Support\Str::limit(strip_tags((string) ($result['snippet'] ?? '')), 400),
            'reason' => $reason,
            'source_url' => $result['source_url'] ?? null,
            'product_identity' => $result['product_identity'] ?? [],
            'kind' => OfferUrl::isListing($url) || preg_match('~/(?:click|redirect)/offer/?~i', (string) parse_url($url, PHP_URL_PATH))
                || in_array($reason, ['non_offer_page', 'aggregate_or_multiple_offers', 'ambiguous_product'], true) ? 'reference' : 'offer',
        ];
        if ($lead['kind'] === 'offer' && in_array($reason, ['unavailable', 'unknown_availability'], true)
            && Currencies::exists((string) ($result['price_currency'] ?? '')) && ($result['price'] ?? 0) > 0) {
            $lead['price'] = (float) $result['price'];
            $lead['currency'] = $result['price_currency'];
        }
        if ($lead['kind'] === 'offer' && in_array($reason, ['unavailable', 'unknown_availability'], true)) {
            $lead['availability'] = $result['availability'] ?? null;
            $checkedAt = $result['verified_at'] ?? null;
            $lead['checked_at'] = $checkedAt instanceof \DateTimeInterface ? $checkedAt->format(DATE_ATOM) : $checkedAt;
        }
        if ($lead['kind'] === 'offer' && isset($result['discovery_quote'])) {
            $lead['discovery_quote'] = $result['discovery_quote'];
            $lead['code_unconfirmed'] = ! $matches;
        }

        $this->leads->put($url, $this->addIndexQuote($lead, $result));
    }

    private function addIndexQuote(array $lead, array $candidate): array
    {
        $source = $candidate['search_index'] ?? null;
        $title = (string) ($candidate['title'] ?? '');
        if (isset($lead['discovery_quote']) || ! is_string($source) || $lead['kind'] !== 'offer'
            || ! in_array($lead['reason'], self::OFFER_READ_FAILURES, true) || ! OfferUrl::hasOfferPath($lead['url'])
            || ! $this->matchesIdentity($title) || ! $this->preferences()->allowsResult($title, $lead['url'])) {
            return $lead;
        }

        $snippet = (string) ($candidate['snippet'] ?? $candidate['content'] ?? '');
        if ($quote = SearchLeadPrice::fromSnippet($snippet, $source)) {
            $lead['discovery_quote'] = $quote;
        }

        return $lead;
    }

    public function getLookupQuery(): string
    {
        return $this->lookupQuery ?? Cache::get($this->getCacheKey('lookup_query', (string) $this->searchQuery), (string) $this->searchQuery);
    }

    public function matchesIdentity(string $title, array $identifiers = [], ?string $partNumber = null): bool
    {
        $reference = $this->referenceIdentifiers ?? Cache::get($this->getCacheKey('lookup_identifiers', (string) $this->searchQuery), []);
        if ($reference !== [] && $identifiers !== []) {
            return array_intersect($reference, $identifiers) !== [];
        }

        return app(SearchOfferVerifier::class)->matchesQuery($this->getLookupQuery(), $title, $identifiers, $partNumber);
    }

    private function captureSearchIdentity(array $offer): void
    {
        if ($this->searchIdentity !== []) {
            return;
        }

        $identifiers = array_values(array_filter($offer['product_identifiers'] ?? [], SearchOfferVerifier::isGtin(...)));
        $identity = array_filter([
            'upc' => count($identifiers) === 1 ? $identifiers[0] : null,
            'part_number' => data_get($offer, 'product_identity.part_number'),
            'brand' => data_get($offer, 'product_identity.brand'),
            'model' => data_get($offer, 'product_identity.model'),
        ]);
        if (isset($identity['upc']) || isset($identity['part_number']) || isset($identity['model'])) {
            $this->searchIdentity = $identity;
        }
    }

    public function restart(): self
    {
        $this->setIsComplete(false);
        Cache::forget($this->getCacheKey('urls', (string) $this->searchQuery));
        Cache::forget($this->getCacheKey('leads', (string) $this->searchQuery));
        $lookupQuery = $this->getLookupQuery();
        $countries = $this->preferences()->fallbackCountries();
        foreach (SearchFallbackService::providers() as $provider) {
            foreach ($countries as $country) {
                Cache::forget($this->getCacheKey($provider.'-results:'.$country, $lookupQuery));
            }
        }
        for ($page = 1; $page <= $this->getMaxPages(); $page++) {
            $this->flushRawResultsCache($page);
        }

        return $this;
    }

    /**
     * Log the final headline for the search. This entry is what the user sees
     * in the collapsed search log, so an empty result set is surfaced as a
     * warning (e.g. the search backend was unreachable) rather than a quiet
     * "completed" with no explanation.
     */
    protected function logCompletion(string $searchQuery): self
    {
        if ($this->results->isEmpty()) {
            return $this->log(
                'No verified available offers found for ":query". Expand the log for details.',
                ['icon' => Icons::Warning->value], ['query' => $searchQuery]
            );
        }

        return $this->log('Completed research for: :query', parameters: ['query' => $searchQuery]);
    }

    public function getSearchUrl(): ?string
    {
        return data_get(self::getSettings(), 'url');
    }

    public function getMaxPages(): int
    {
        return data_get(self::getSettings(), 'max_pages', self::DEFAULT_MAX_PAGES);
    }

    public function getMaxPricedResults(): int
    {
        if ($this->maxPricedResults !== null) {
            return $this->maxPricedResults;
        }
        return max(
            1,
            (int) data_get(self::getSettings(), 'max_priced_results', self::DEFAULT_MAX_PRICED_RESULTS)
        );
    }

    public function getProductSourceResults(): self
    {
        if (! $this->preferences()->uses('product_sources')) { return $this; }
        // If a specific product source is set, use only that one
        if ($this->productSource) {
            if ($this->productSource->user_id !== $this->userId) {
                throw new \RuntimeException('Źródło produktów nie należy do użytkownika zlecającego wyszukiwanie.');
            }
            $sources = collect([$this->productSource]);
        } else {
            $sources = ProductSource::query()->enabled()->where('user_id', $this->userId)->orderBy('weight')->limit(100)->get();
        }

        $this->log('Using :count product source|Using :count product sources', parameters: ['count' => $sources->count()]);

        $sources->each(function ($source) {
            /** @var ProductSource $source */
            try {
                $results = $source->search($this->getLookupQuery());
                $this->log('Found :count result via :source|Found :count results via :source', parameters: ['count' => $results->count(), 'source' => $source->name]);
                $this->results = $this->results->merge($results);
            } catch (Throwable $e) {
                $this->providerFailed = true;
                $msg = __('Error searching via :source', ['source' => $source->name]);
                $this->log('Error searching via :source', ['icon' => Icons::Warning->value], ['source' => $source->name]);
                logger()->error($msg.'. Błąd: '.$e->getMessage(), [
                    'backtrace' => $e->getTraceAsString(),
                ]);
            }
        });

        return $this;
    }

    public function getDiscoveryResults(): self
    {
        if (! $this->preferences()->uses('discovery') || ! ProductDiscoveryService::isEnabled()) {
            return $this;
        }

        try {
            $discovery = resolve(ProductDiscoveryService::class);
            $identity = Arr::only($this->searchIdentity, ['upc', 'part_number']);
            $results = $discovery->search($this->getLookupQuery(), $this->preferences(), $identity);
            $this->results = $this->results->merge($results);
            $this->providerDiagnostics = $discovery->diagnostics;
            $failures = collect($discovery->diagnostics)->filter(fn ($provider) => ($provider['status'] ?? 'ok') !== 'ok');
            if ($results->isNotEmpty() || $failures->isEmpty()) {
                $this->log('Found :count result via Discovery|Found :count results via Discovery', parameters: ['count' => $results->count()]);
            }
            foreach ($failures->groupBy('status') as $reason => $providers) {
                $this->providerFailed = true;
                $this->log('Offer search unavailable (:countries): :reason. Trying other sources.', ['icon' => Icons::Warning->value], [
                    'countries' => $providers->pluck('country')->filter()->unique()->implode(', ') ?: implode(', ', $this->preferences()->get('countries')),
                    'reason' => ProductDiscoveryService::failureMessage($reason),
                ]);
            }
        } catch (Throwable $e) {
            $this->providerFailed = true;
            $this->log('Error fetching results via Discovery: :error',
                ['icon' => Icons::Warning->value], ['error' => UiMessage::failure($e)]);
            logger()->warning('Wyszukiwanie ofert nie powiodło się', ['error' => $e->getMessage()]);
        }

        return $this;
    }

    public function getRawResults(): self
    {
        $this->log('Fetching raw search results');

        $results = [];
        $diagnosticsCount = count($this->providerDiagnostics);

        // For each page, get the results and merge them into the results array.
        for ($page = 1; $page <= $this->getMaxPages(); $page++) {
            // Merge page results, cache if not already cached.
            $results = array_merge(
                $results,
                $this->getRawResultsForPage($page)
            );
        }

        $this->results = $this->results->merge($results);

        $degraded = count($this->providerDiagnostics) > $diagnosticsCount;
        if (! $degraded || $results !== []) {
            $this->log('Found :count result via SearchXNG|Found :count results via SearchXNG', parameters: ['count' => count($results)]);
        }
        logger()->info('Zakończono wyszukiwanie SearXNG.', [
            'event' => 'search.provider_completed',
            'provider' => 'searxng',
            'results' => count($results),
            'status' => $degraded ? ($results === [] ? 'unavailable' : 'partial') : 'ok',
        ]);

        return $this;
    }

    private function searchRelatedQueries(): void
    {
        $minimumStores = min((int) config('search_offers.followup_min_stores'), $this->getMaxPricedResults());
        $maxQueries = max(0, (int) config('search_offers.followup_max_queries'));
        if ($maxQueries === 0 || ! $this->preferences()->uses('searxng') || ! IntegrationHelper::isSearchEnabled()
            || $this->verifiedStoreCount() >= $minimumStores) {
            return;
        }

        $query = $this->getLookupQuery();
        $identity = $this->searchIdentity;
        $number = $identity['part_number'] ?? $identity['model'] ?? null;
        $lead = $this->leads->firstWhere('kind', 'offer');
        $domain = parse_url($lead['url'] ?? (string) $this->searchQuery, PHP_URL_HOST);
        $queries = collect([
            $identity['upc'] ?? null,
            $number ? trim(($identity['brand'] ?? '').' '.$number) : null,
            $domain && ! str_contains(Str::lower($query), 'site:') ? 'site:'.$domain.' '.$query : null,
        ])->filter(fn (?string $value): bool => filled($value) && strcasecmp($value, $query) !== 0)
            ->unique(fn (string $value): string => Str::lower($value))->take($maxQueries);

        foreach ($queries as $followup) {
            $this->log('Trying an additional product search: :query', parameters: ['query' => $followup]);
            $this->verifyAdditionalResults($this->getRawResultsForPage(1, $followup), (int) config('search_offers.followup_max_candidates'));
            if ($this->verifiedStoreCount() >= $minimumStores) {
                break;
            }
        }
    }

    private function verifiedStoreCount(array $trackedHosts = []): int
    {
        return $this->results->map(fn (array $result): string => Url::normalizeHost((string) parse_url($result['url'], PHP_URL_HOST)))
            ->concat($trackedHosts)->filter()->unique()->count();
    }

    private function searchWithPersonalAi(): void
    {
        if ($this->userId === null || $this->personalAiRevision === null || $this->personalAiRunId === null
            || ! $this->preferences()->uses('searxng') || $this->results->count() >= $this->getMaxPricedResults()) {
            return;
        }

        $followUp = app(PersonalAiSearch::class)->followUp(
            $this->userId, $this->personalAiRevision, $this->personalAiRunId, $this->getLookupQuery(),
            context: [
                'identifiers' => Arr::only($this->searchIdentity, ['upc', 'part_number', 'brand', 'model']),
                'markets' => $this->preferences()->fallbackCountries(),
                'language' => $this->preferences()->fallbackLanguage(),
            ],
            canUsePhrase: IntegrationHelper::isSearchEnabled() || SearchFallbackService::canSearch(),
        );
        if ($followUp['web_search_failed'] ?? false) {
            $this->providerFailed = true;
            $this->providerDiagnostics[] = ['provider' => 'chatgpt', 'status' => 'unavailable', 'results' => 0];
            $this->log('ChatGPT web search unavailable. Check the connection in My AI.', ['icon' => Icons::Warning->value]);

            return;
        }
        if (isset($followUp['sources'])) {
            $count = count($followUp['sources']);
            $this->providerDiagnostics[] = ['provider' => 'chatgpt', 'status' => 'ok', 'results' => $count];
            logger()->info('ChatGPT zakończył wyszukiwanie w sieci. Liczba cytowanych źródeł: '.$count.'.', [
                'event' => 'search.provider_completed', 'provider' => 'chatgpt', 'actor_id' => $this->userId, 'results' => $count,
            ]);
            $this->log('ChatGPT web search returned :total cited sources.', parameters: ['total' => $count]);
            $this->verifyAdditionalResults($this->indexCandidates($followUp['sources'], 'ChatGPT'), (int) config('search_offers.followup_max_candidates'));

            return;
        }
        if (! array_key_exists('query', $followUp)) {
            return;
        }
        if (($proposal = $followUp['query']) === null) {
            $this->log('Personal AI did not return an additional search phrase.');

            return;
        }

        $this->log('Personal AI suggested an additional search: :query', parameters: ['query' => $proposal]);
        if (IntegrationHelper::isSearchEnabled()) {
            $this->verifyAdditionalResults($this->getRawResultsForPage(1, $proposal), (int) config('search_offers.followup_max_candidates'));

            return;
        }

        $this->searchWithFallback($proposal);
    }

    private function searchWithFallback(?string $searchPhrase = null): void
    {
        $preferences = $this->preferences();
        $minimumStores = min((int) config('search_offers.followup_min_stores'), $this->getMaxPricedResults());
        $hasReadFailure = $this->leads->contains(fn (array $lead): bool => $lead['kind'] === 'offer'
            && in_array($lead['reason'], self::OFFER_READ_FAILURES, true));
        $hasEnoughOffers = $this->results->isNotEmpty()
            && (! $hasReadFailure || $this->verifiedStoreCount() >= $minimumStores);
        if (! $preferences->uses('searxng') || (! $this->broaderCoverage && $searchPhrase === null
            && $hasEnoughOffers && $this->additionalStoresProduct === null)) {
            return;
        }

        $fallback = app(SearchFallbackService::class);
        $providers = array_filter(SearchFallbackService::providers(), $fallback->isConfigured(...));
        if ($providers === []) {
            return;
        }

        $query = $searchPhrase ?? $this->getLookupQuery();
        $language = $preferences->fallbackLanguage();
        $trackedHosts = $this->additionalStoresProduct?->urls()->pluck('url')
            ->map(fn ($url): string => Url::normalizeHost((string) parse_url((string) $url, PHP_URL_HOST)))->all() ?? [];

        foreach ($preferences->fallbackCountries() as $country) {
            $knownStoreCount = $this->verifiedStoreCount($trackedHosts);
            foreach ($providers as $index => $provider) {
                if ($this->results->count() >= $this->getMaxPricedResults()) {
                    return;
                }

                $result = $this->fallbackResults($fallback, $provider, $query, $country, $language);
                if ($result['status'] === 'unsupported_country') {
                    continue;
                }
                if ($result['status'] !== 'ok') {
                    unset($providers[$index]);

                    continue;
                }

                $this->verifyAdditionalResults(
                    $this->indexCandidates($result['candidates'], $provider === 'serper' ? 'Serper.dev' : ucfirst($provider)),
                    (int) config("services.{$provider}.max_results"),
                );
                if ((! $this->broaderCoverage || $searchPhrase !== null)
                    && $this->verifiedStoreCount($trackedHosts) > $knownStoreCount) {
                    break;
                }
            }
        }
    }

    private function fallbackResults(SearchFallbackService $fallback, string $provider, string $query, string $country, ?string $language): array
    {
        $key = $this->getCacheKey($provider.'-results:'.$country, $query);
        $result = Cache::get($key);
        if (! is_array($result)) {
            $result = $fallback->search($provider, $query, $country, $language);
            if ($result['status'] === 'ok') {
                Cache::put($key, $result, now()->addMinutes(self::CACHE_TTL_MINS));
            }
        }
        if ($result['status'] === 'unsupported_country') {
            return $result;
        }

        $count = count($result['candidates']);
        $this->providerDiagnostics[] = ['provider' => $provider, 'country' => $country, 'status' => $result['status'], 'results' => $count];
        $providerName = $provider === 'serper' ? 'Serper.dev' : ucfirst($provider);
        logger()->info('Źródło zapasowe '.$providerName.' ('.$country.'): '.$count.' wyników, status '.$result['status'].'.', [
            'event' => 'search.fallback_completed', 'provider' => $provider, 'country' => $country,
            'status' => $result['status'], 'results' => $count,
        ]);
        $parameters = ['provider' => $providerName];
        if ($result['status'] === 'ok') {
            $this->log(':provider backup search returned :count links', parameters: $parameters + ['count' => $count]);
        } else {
            $this->providerFailed = true;
            $this->log(match ($result['status']) {
                'quota_exhausted' => 'The free :provider quota is exhausted',
                'requires_free_plan' => 'Tavily backup search requires the free plan with pay-as-you-go disabled',
                'rate_limited' => ':provider has temporarily limited the search rate',
                'credentials_rejected' => ':provider rejected the API credentials',
                default => ':provider backup search is temporarily unavailable',
            }, ['icon' => Icons::Warning->value], $parameters);
        }

        return $result;
    }

    private function verifyAdditionalResults(array $candidates, int $maximum): void
    {
        $previous = $this->results;
        $remaining = $this->getMaxPricedResults() - $previous->count();
        if ($remaining <= 0 || $maximum <= 0) {
            return;
        }

        $candidates = collect($candidates)->filter(function ($candidate): bool {
            $rawUrl = data_get($candidate, 'url');
            $url = is_string($rawUrl) ? OfferUrl::normalize($rawUrl) : null;

            if ($url === null) {
                return false;
            }
            if (! isset($this->checkedUrls[$url])) {
                return true;
            }
            if ($lead = $this->leads->get($url)) {
                $this->leads->put($url, $this->addIndexQuote($lead, $candidate));
            }

            return false;
        });
        if ($candidates->isEmpty()) {
            return;
        }

        $limit = min($maximum, $this->candidateLimit ?? $maximum);
        $this->results = $candidates;
        try {
            $newResults = $this->filterResults($limit)->normalizeStructure()->addStores()->hydrateWithScrapedData($limit, $remaining)->results;
        } finally {
            $this->results = $previous;
        }
        $this->results = $previous->concat($newResults)->unique('url')->values();
    }

    protected function getRawResultsForPage(int $page, ?string $query = null): array
    {
        if (blank($this->getSearchUrl())) {
            return [];
        }

        try {
            $key = $this->getRawResultsCacheKey($page, $query);
            $cached = Cache::get($key);
            if (is_array($cached)) {
                return $this->indexCandidates($cached, 'SearXNG');
            }

            $settings = self::getSettings();
            $request = Http::timeout(max(1, (int) data_get($settings, 'timeout', 15)));
            // This is a private backend call. Identify this container, never
            // forward a visitor-supplied header or fabricate a loopback IP.
            $address = gethostbyname(gethostname());
            if (filter_var($address, FILTER_VALIDATE_IP)) {
                $request->withHeaders(['X-Real-IP' => $address]);
            }
            $response = $request
                ->get($this->getSearchUrl(), [
                    'format' => 'json',
                    'q' => trim(preg_replace('/(?<!\S)[!?]braveapi(?=\s|$)/i', '', $query ?? $this->getLookupQuery())),
                    'pageno' => $page,
                    'language' => $this->preferences()->get('language'),
                    'disabled_engines' => 'braveapi__general,braveapi__web,braveapi__shopping',
                ])
                ->throw();

            $results = $response->json('results');
            $unresponsiveEngines = $response->json('unresponsive_engines', []);
            if (! is_array($results) || ! is_array($unresponsiveEngines)) {
                throw new \UnexpectedValueException('Nieprawidłowa odpowiedź SearXNG.');
            }

            if ($unresponsiveEngines === []) {
                Cache::put($key, $results, now()->addMinutes(self::CACHE_TTL_MINS));
            } else {
                $this->recordSearxngFailure(count($results));
                $this->logUnresponsiveEngines($unresponsiveEngines);
            }

            return $this->indexCandidates($results, 'SearXNG');
        } catch (Throwable $e) {
            $this->recordSearxngFailure();
            logger()->warning('Nie udało się pobrać wyników z SearXNG.', ['event' => 'search.provider_failed', 'provider' => 'searxng', 'error_type' => $e::class]);
            $this->log(
                'Error fetching results via SearchXNG: :error',
                ['icon' => Icons::Warning->value], ['error' => UiMessage::failure($e)]
            );
        }

        return [];
    }

    private function indexCandidates(array $candidates, string $source): array
    {
        return array_map(
            fn (array $candidate): array => array_replace($candidate, ['search_index' => $source]),
            array_filter($candidates, is_array(...)),
        );
    }

    private function recordSearxngFailure(int $results = 0): void
    {
        $this->providerFailed = true;
        $this->providerDiagnostics[] = [
            'provider' => 'searxng',
            'status' => $results > 0 ? 'partial' : 'unavailable',
            'results' => $results,
        ];
    }

    /**
     * Surface engines that SearXNG could not reach so a zero-result search is
     * diagnosable (e.g. rate limiting or CAPTCHA on upstream engines) rather
     * than looking like an empty result set.
     *
     * @param  array<int, array{0?: string, 1?: string}|string>  $unresponsiveEngines
     */
    protected function logUnresponsiveEngines(array $unresponsiveEngines): void
    {
        foreach ($unresponsiveEngines as $engine) {
            $name = is_array($engine) ? ($engine[0] ?? null) : $engine;
            if (! is_string($name) || ! preg_match('/\A[a-z0-9 ._-]{1,60}\z/i', $name)) {
                continue;
            }
            $detail = is_array($engine) && is_string($engine[1] ?? null) ? strtolower($engine[1]) : '';
            $reason = match (true) {
                str_contains($detail, 'captcha') => 'CAPTCHA required',
                str_contains($detail, 'access denied') => 'Access denied by provider',
                str_contains($detail, 'too many request') => 'Too many requests',
                str_contains($detail, 'timeout') => 'The service did not respond in time.',
                default => 'Search engine temporarily unavailable',
            };

            logger()->warning('SearXNG pominął silnik '.$name.': '.__($reason, [], 'pl').'.', [
                'event' => 'search.engine_unavailable', 'provider' => 'searxng', 'engine' => $name, 'reason' => $reason,
            ]);
            $this->log('Search engine :engine: :reason', ['icon' => Icons::Warning->value], [
                'engine' => $name, 'reason' => UiMessage::token($reason),
            ]);
        }
    }

    public function flushRawResultsCache(int $page = 1): self
    {
        Cache::forget($this->getRawResultsCacheKey($page));

        return $this;
    }

    private function getRawResultsCacheKey(int $page, ?string $query = null): string
    {
        return $this->getCacheKey('searxng-results', $this->searchQuery).':page-'.$page.($query === null ? '' : ':'.sha1($query));
    }

    public function filterResults(?int $limit = null): self
    {
        $this->log('Filtering incompatible results');
        $byUrl = [];

        foreach ($this->results as $result) {
            $url = data_get($result, 'url');

            if (! is_string($url) || ! app(SearchOfferVerifier::class)->permitsUrl($url)
                || ! $this->preferences()->allowsResult((string) data_get($result, 'title', ''), $url)) {
                continue;
            }

            $url = OfferUrl::normalize($url) ?? $url;
            $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (in_array($extension, $this->ignoredExtensions, true)) {
                continue;
            }

            $byUrl[$url] ??= $result;
            if (isset($result['discovery_quote'])) {
                $byUrl[$url]['discovery_quote'] ??= $result['discovery_quote'];
            }
        }
        $this->results = collect($byUrl)->values();

        $limit ??= $this->candidateLimit;
        if ($limit !== null) {
            $this->results = $this->results->take($limit)->values();
        }

        return $this;
    }

    public function normalizeStructure(): self
    {
        $this->results = $this->results->map(function ($result, $idx) {
            return [
                'title' => data_get($result, 'title'),
                'url' => OfferUrl::normalize(data_get($result, 'url')) ?? data_get($result, 'url'),
                'snippet' => data_get($result, 'content'),
                'thumbnail' => data_get($result, 'thumbnail'),
                'domain' => parse_url(data_get($result, 'url'), PHP_URL_HOST),
                'relevance' => $idx,
                'discovery_quote' => data_get($result, 'discovery_quote'),
                'search_index' => data_get($result, 'search_index'),
            ];
        });

        return $this;
    }

    protected function addStores(): self
    {
        $this->log('Adding stores to search results');

        $domains = array_values(array_filter(
            $this->results->pluck('domain')->all(),
            fn ($domain) => filled($domain)
        ));

        $stores = $domains === []
            ? collect()
            : Store::query()->select('id', 'domains')->domainFilter($domains)->get();

        $this->results = $this->results
            ->map(function ($result) use ($stores) {
                $store = $stores->filter(fn ($store) => $store->hasDomain($result['domain']))->first();
                $result['store_id'] = $store->id ?? null;

                return $result;
            });

        return $this;
    }

    public function hydrateWithScrapedData(?int $candidateLimit = null, ?int $pricedLimit = null): self
    {
        $this->log('Hydrating results');

        $existing = $this->getUrlResearch();
        $candidateLimit ??= $this->candidateLimit;
        $maxPricedResults = $pricedLimit ?? $this->getMaxPricedResults();
        $pricedResultsCount = 0;
        $hydratedResults = collect();

        $pending = $this->results->all();
        $seen = array_fill_keys($this->results->pluck('url')->all(), true);
        $linked = 0;
        for ($index = 0; $index < count($pending) && ($candidateLimit === null || $index < $candidateLimit); $index++) {
            $result = $pending[$index];
            $this->checkedUrls[$result['url']] = true;
            $originalTitle = $result['title'] ?? null;
            $logArgs = collect($result)->only(['title', 'url', 'domain'])->all();
            $cachedResult = $existing->get($result['url']);

            $ttl = max(1, (int) config('search_offers.verification_ttl_seconds'));
            if ($cachedResult && $cachedResult->verification_version === SearchOfferVerifier::VERSION
                && $cachedResult->verified_at?->gt(now()->subSeconds($ttl))) {
                $this->log('Using cache ":title" (:domain)', ['subtitle' => $result['url'], 'icon' => Icons::Database->value], $logArgs);

                $result = array_merge($result, Arr::only($cachedResult->toArray(), [
                    'html', 'title', 'image', 'price', 'store_id', 'strategies', 'execution_time',
                    'verified_offer', 'availability', 'price_currency', 'verified_at', 'verification_version', 'verification_reason', 'product_identifiers', 'product_identity',
                ]));
                // toArray serializes dates as UTC. Preserve the cast date object
                // so saving a cached row cannot shift a local SQL DATETIME.
                $result['verified_at'] = $cachedResult->verified_at;
            } else {
                $timeStart = microtime(true);
                $this->log('Analyzing ":title" (:domain)', ['subtitle' => $result['url']], $logArgs);

                try {
                    $result = array_merge($result, $this->getHydratedResultData($result));
                    $result['url'] = $result['canonical_url'] ?? $result['url'];
                    $canonicalDomain = parse_url($result['url'], PHP_URL_HOST);
                    if ($canonicalDomain !== ($result['domain'] ?? null)) {
                        $result['store_id'] = Store::query()->domainFilter($canonicalDomain)->value('id');
                        $result['domain'] = $canonicalDomain;
                    }
                    $logArgs = ['title' => $result['title'] ?? $originalTitle, 'url' => $result['url'], 'domain' => $canonicalDomain];

                    if (! empty($result['verified_offer']) && $this->matchesIdentity(SearchOfferVerifier::matchTitle($result), $result['product_identifiers'] ?? [], data_get($result, 'product_identity.part_number'))) {
                        $this->replaceLastLogEntry('Price found ":title" (:domain)', ['icon' => Icons::Success->value, 'subtitle' => $result['url']], $logArgs);
                    } elseif (filled($result['price'] ?? null)) {
                        $this->replaceLastLogEntry('Product data read ":title" (:domain). Offer verification is required.', ['icon' => Icons::Warning->value], $logArgs);
                    } else {
                        $this->replaceLastLogEntry('No Price found ":title" (:domain)', ['icon' => Icons::Warning->value], $logArgs);
                    }
                } catch (Throwable $e) {
                    // Never put getTrace() into the search log cache - frames can contain
                    // Closures and will throw "Serialization of 'Closure' is not allowed",
                    // aborting the job before setIsComplete() runs. Catch Throwable so
                    // TypeError and friends also stay per-result instead of killing the job.
                    logger()->warning('Uzupełnianie wyników wyszukiwania nie powiodło się', [
                        'url' => $result['url'],
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                    $this->log('Failed for ":title": :error', [
                        'subtitle' => $result['url'],
                        'icon' => Icons::Warning->value,
                    ], array_merge($logArgs, ['error' => UiMessage::failure($e)]));
                }

                $result['execution_time'] = (microtime(true) - $timeStart);
            }

            // A blocked page or an article often has no structured product title.
            // Preserve the search engine's evidence without accepting its price.
            if (blank($result['title'] ?? null)) { $result['title'] = $originalTitle; }
            $result['url'] = $result['canonical_url'] ?? $result['url'];
            $this->checkedUrls[$result['url']] = true;
            if (empty($result['verified_offer']) && empty($result['from_mention']) && filled($result['html'] ?? null)) {
                foreach (app(SearchLeadExtractor::class)->links($result['html'], $result['url'], $this->getLookupQuery(), $this->preferences()) as $candidate) {
                    if ($linked >= max(0, (int) config('search_offers.max_linked_candidates', 8))) { break; }
                    if (isset($seen[$candidate['url']]) || isset($this->checkedUrls[$candidate['url']])) { continue; }
                    $seen[$candidate['url']] = true;
                    array_splice($pending, $index + 1, 0, [$candidate]);
                    $linked++;
                }
            }
            $hydratedResults->push($result);
            $this->persistUrlResearchResult($result);

            $matches = $this->matchesIdentity(SearchOfferVerifier::matchTitle($result), $result['product_identifiers'] ?? [], data_get($result, 'product_identity.part_number'))
                && $this->preferences()->allowsResult((string) ($result['title'] ?? ''), $result['url']);
            if ($matches && in_array($result['verification_reason'] ?? '', ['confirmed', 'unavailable', 'unknown_availability', 'unconfirmed_price'], true)) {
                $this->captureSearchIdentity($result);
            }
            if (empty($result['verified_offer']) || ! $matches) {
                $this->rememberLead($result);
                $reason = empty($result['verified_offer']) ? ($result['verification_reason'] ?? 'unconfirmed') : 'different_product';
                $this->log('Rejected offer: :reason', ['icon' => Icons::Warning->value, 'subtitle' => $result['url']], [
                    'reason' => UiMessage::token(match ($reason) {
                        'unavailable' => 'The product is unavailable.',
                        'unknown_availability' => 'The store did not confirm availability.',
                        'different_product' => 'The product model or variant does not match.',
                        'fetch_failed', 'unconfirmed_product' => 'The offer page could not be verified.',
                        'fetch_timeout' => 'Store request timed out',
                        'insecure_redirect' => 'HTTPS to HTTP redirect blocked',
                        'access_denied' => 'Store denied access',
                        'aggregate_or_multiple_offers', 'ambiguous_product' => 'The page contains multiple offers or variants.',
                        'non_offer_page', 'excluded_url', 'excluded_or_empty' => 'This page is not a direct store offer.',
                        default => 'The product price or currency could not be confirmed.',
                    }),
                ]);
                $hydratedResults->pop();
                continue;
            }

            if ($hydratedResults->where('url', $result['url'])->count() === 1) { $pricedResultsCount++; }

            if ($pricedResultsCount < $maxPricedResults) {
                continue;
            }

            $this->log('Stopping search after finding :count priced result|Stopping search after finding :count priced results', parameters: ['count' => $pricedResultsCount]);

            break;
        }

        $this->results = $hydratedResults->unique('url')->values();

        if ($this->leads->isNotEmpty()) {
            $this->log('Additional product leads found: :count', parameters: ['count' => $this->leads->count()]);
        }

        return $this;
    }

    protected function getHydratedResultData(array $result): array
    {
        $url = $result['url'];
        if ($this->initialOffer !== [] && OfferUrl::normalize($url) === OfferUrl::normalize((string) $this->searchQuery)) {
            return $this->initialOffer;
        }

        $offer = app(SearchOfferVerifier::class)->verifyUrl($url);
        $exa = app(ExaOfferReader::class);
        if ($this->exaReads >= (int) config('search_offers.max_exa_reads')
            || ! $exa->canRead($url, $offer['verification_reason'] ?? null)) {
            return $offer;
        }

        $this->exaReads++;
        $result = $exa->read($url, $offer);
        if (data_get($result, 'product_identity.read_source') === 'Exa') {
            $this->log('Offer details read via Exa', ['subtitle' => $url]);
        }

        return $result;
    }

    protected function persistUrlResearchResult(array $result): void
    {
        try {
            $payload = collect($result)->only([
                'html', 'title', 'image', 'price', 'store_id', 'strategies', 'execution_time',
                'verified_offer', 'availability', 'price_currency', 'verified_at', 'verification_version', 'verification_reason', 'product_identifiers', 'product_identity',
            ])->all();

            // Every scraped string can carry a legacy encoding, not just the body.
            foreach (['html', 'title', 'image'] as $field) {
                if (is_string($payload[$field] ?? null) && $payload[$field] !== '') {
                    $payload[$field] = $this->sanitizeUtf8($payload[$field]);
                }
            }

            UrlResearch::updateOrCreate(['url' => $result['url'], 'user_id' => $this->userId], $payload);
        } catch (Throwable $e) {
            // Persistence failures must not abort the rest of the search job.
            logger()->warning('Nie udało się zapisać analizy adresu URL', [
                'url' => $result['url'],
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Normalize scraped HTML to UTF-8 so utf8mb4 MySQL / cache stores do not reject it.
     *
     * Prefer Windows-1252 conversion only for single-byte legacy content. Bodies
     * that already contain UTF-8 multi-byte sequences are repaired in place so
     * mostly-UTF-8 pages are not wholesale re-decoded as Windows-1252.
     */
    protected function sanitizeUtf8(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        if (! preg_match('/[\xC2-\xF4][\x80-\xBF]/', $value)) {
            $converted = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');

            if (mb_check_encoding($converted, 'UTF-8')) {
                return $converted;
            }
        }

        $repaired = @iconv('UTF-8', 'UTF-8//IGNORE', $value);

        return is_string($repaired) && mb_check_encoding($repaired, 'UTF-8') ? $repaired : '';
    }

    public static function getSettings(): array
    {
        return IntegrationHelper::getSearchSettings();
    }

    public function getUrlResearch(): Collection
    {
        return UrlResearch::query()
            ->where('user_id', $this->userId)
            ->whereIn('url', $this->results->pluck('url'))
            ->get()
            ->keyBy('url');
    }

    protected function getCacheKey(string $type, string $key): string
    {
        $product = $this->additionalStoresProduct ? ':product:'.$this->additionalStoresProduct->getKey() : '';

        return self::CACHE_KEY.'v6:'.$type.':'.($this->userId ?? 'public').':'.($this->productSource->id ?? 'all').$product.':'.$this->preferences()->fingerprint().':'.md5($key);
    }

    protected function getInProgressKey(): string
    {
        return $this->getCacheKey('in_progress', $this->searchQuery);
    }

    protected function getIsCompleteKey(): string
    {
        return $this->getCacheKey('complete', $this->searchQuery);
    }

    protected function getLogKey(): string
    {
        return $this->getCacheKey(self::LOG_KEY, $this->searchQuery);
    }

    public function getInProgress(?string $searchQuery = null): false|string
    {
        if ($searchQuery) {
            $this->searchQuery = $searchQuery;
        }

        return Cache::get($this->getInProgressKey(), false);
    }

    protected function setInProgress(bool $inProgress): self
    {
        if ($inProgress) {
            Cache::put($this->getInProgressKey(), now()->toDateTimeString(), now()->addMinutes(self::CACHE_TTL_MINS));
        } else {
            Cache::forget($this->getInProgressKey());
        }

        return $this;
    }

    public function getIsComplete(): false|string
    {
        return Cache::get($this->getIsCompleteKey(), false);
    }

    protected function setIsComplete(bool $complete): self
    {
        if ($complete) {
            Cache::put($this->getIsCompleteKey(), now()->toDateTimeString(), now()->addMinutes(self::CACHE_TTL_MINS));
        } else {
            Cache::forget($this->getIsCompleteKey());
        }

        return $this;
    }

    public function log(string $message, array $data = [], array $parameters = []): self
    {
        if ($this->quiet) {
            return $this;
        }

        $cache = Cache::get($this->getLogKey(), []);

        $token = $parameters !== [] ? UiMessage::token($message, $parameters) : UiMessage::fromLegacy($message);
        $cache[] = UiMessage::entry($token['key'], $token['parameters'], array_merge(['icon' => Icons::Search->value], $data));

        Cache::put($this->getLogKey(), $cache, now()->addMinutes(self::LOG_TTL_MINS));

        if ($this->useLaravelLog) {
            logger()->info(UiMessage::render($token), $data);
        }

        return $this;
    }

    public function replaceLastLogEntry(string $message, array $data = [], array $parameters = []): self
    {
        if ($this->quiet) {
            return $this;
        }

        $cache = Cache::get($this->getLogKey(), []);

        if (! empty($cache)) {
            $last = array_pop($cache);
            Cache::put($this->getLogKey(), $cache, now()->addMinutes(self::LOG_TTL_MINS));
        }

        $this->log($message, array_merge($last['data'] ?? [], $data), $parameters);

        return $this;
    }

    public function setUseLaravelLog(bool $useLaravelLog): self
    {
        $this->useLaravelLog = $useLaravelLog;

        return $this;
    }

    public function setQuiet(bool $quiet): self
    {
        $this->quiet = $quiet;

        return $this;
    }

    public function getLog(?string $searchQuery = null): array
    {
        if ($searchQuery) {
            $this->searchQuery = $searchQuery;
        }

        return Cache::get($this->getLogKey(), []);
    }

    public function logReset(): self
    {
        if ($this->quiet) {
            return $this;
        }

        Cache::delete($this->getLogKey());

        return $this;
    }

    public static function canSearch(): bool
    {
        return ProductDiscoveryService::isEnabled()
            || IntegrationHelper::isSearchEnabled()
            || SearchFallbackService::canSearch()
            || (SearchPreferences::forUser(auth()->id())->uses('searxng')
                && app(PersonalAiSearch::class)->active(auth()->user())?->kind === UserAiConnection::CHATGPT_PLAN)
            || ProductSource::userScopedQuery()->count() > 0;
    }
}
