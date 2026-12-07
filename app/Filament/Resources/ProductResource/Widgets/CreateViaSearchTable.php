<?php

namespace App\Filament\Resources\ProductResource\Widgets;

use App\Enums\CheckFailureReason;
use App\Enums\StockStatus;
use App\Filament\Resources\ProductResource\Actions\AddSearchResultUrlBulkAction;
use App\Filament\Traits\HasLoadingMessage;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\Url;
use App\Models\UrlResearch;
use App\Providers\Filament\AdminPanelProvider;
use App\Services\CurrencyConverter;
use App\Services\SearchService;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\WithoutUrlPagination;
use Symfony\Component\Intl\Currencies;

class CreateViaSearchTable extends BaseWidget
{
    use HasLoadingMessage;
    use WithoutUrlPagination;

    protected static string $view = 'filament.resources.product-resource.widgets.create-via-search-table';

    public function getLoadingMessage(): string
    {
        return __('Loading search results…');
    }

    public const int DEFAULT_PAGINATION = 100;

    protected $listeners = [
        'updateCreateViaSearchTable' => 'reRenderTable',
        'emptyCreateViaSearchTable' => 'emptyRenderTable',
    ];

    public ?string $searchQuery = null;

    public array $filters = [];

    public ?Product $product = null;

    public ?ProductSource $productSource = null;

    public static function canView(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $query = UrlResearch::query()
            ->searchQuery($this->searchQuery, $this->productSource, $this->product);
        $viewer = auth()->user();
        $currency = $viewer?->primary_currency;
        $prices = null;
        if ($currency !== null) {
            $converter = CurrencyConverter::new();
            $offers = (clone $query)->with('store')->get(['id', 'price', 'price_currency', 'store_id', 'verified_at']);
            $sources = $offers->map(fn (UrlResearch $offer): string => $offer->price_currency ?? $offer->store->currency ?? $converter->targetCurrency());
            $currency = $converter->comparisonCurrency($viewer, $sources)
                ?? $converter->comparisonCurrency($viewer, [$converter->targetCurrency()])
                ?? $currency;
            $prices = $offers->mapWithKeys(function (UrlResearch $offer, int $index) use ($sources, $converter, $currency): array {
                $value = $converter->convertBetween((float) $offer->price, $sources[$index], $currency, $offer->verified_at);

                return [$offer->id => $value === null ? null : round($value, Currencies::getFractionDigits($currency))];
            })->filter(fn (?float $value): bool => $value !== null)->sort();

            $ids = $prices->keys()->all();
            if ($ids !== []) {
                $rank = implode(' ', array_map(fn (int $index): string => 'WHEN ? THEN '.$index, array_keys($ids)));
                $query->orderByRaw('CASE id '.$rank.' ELSE '.count($ids).' END', $ids);
            }
        } else {
            $query->orderByRaw('price IS NULL, price ASC');
        }
        $query->orderByDesc('store_id')->orderByDesc('id');

        return $table
            ->heading(__('Search results for ":query"', ['query' => $this->searchQuery]))
            ->description(($this->product
                ? __('Select the results you want to add to ":title"', ['title' => $this->product->title])
                : __('Select the results you want to add to a new product')).' '.__('Only verified, currently available store offers are shown.'))
            ->query($query)
            ->columns(self::tableColumns())
            ->recordClasses(fn (UrlResearch $record) => empty($record->price) ? 'opacity-50' : '')
            ->filters([
                Filter::make('min')
                    ->label(__('Min price'))
                    ->form([
                        TextInput::make('min_price')->numeric()->nullable()->placeholder('0')->default('0')->suffix($currency),
                    ])
                    ->query(fn (Builder $query, array $data) => $this->filterPrices($query, $data, $prices)),
                Filter::make('max')
                    ->label(__('Max price'))
                    ->form([
                        TextInput::make('max_price')->numeric()->nullable()->placeholder(__('No limit'))->suffix($currency),
                    ])
                    ->query(fn (Builder $query, array $data) => $this->filterPrices($query, $data, $prices)),
            ], layout: FiltersLayout::AboveContent)
            ->paginated(AdminPanelProvider::DEFAULT_PAGINATION)
            ->defaultPaginationPageOption(self::DEFAULT_PAGINATION)
            ->bulkActions([
                AddSearchResultUrlBulkAction::make()->withSearchQuery($this->searchQuery)
                    ->withProductSource($this->productSource)
                    ->withProduct($this->product),
            ])
            ->emptyStateHeading(fn () => __('No results found for ":query"', ['query' => $this->searchQuery]))
            ->emptyStateDescription(fn () => __('No available offers could be confirmed. See additional leads below, if any were found.'))
            ->checkIfRecordIsSelectableUsing(fn (UrlResearch $record): bool => $record->verified_offer
                && $record->availability === 'in_stock' && filled($record->price));
    }

    private function filterPrices(Builder $query, array $data, ?Collection $prices): void
    {
        if ($prices === null) {
            $query->setFilters($data);

            return;
        }
        $min = (float) ($data['min_price'] ?? 0);
        $max = filled($data['max_price'] ?? null) ? (float) $data['max_price'] : null;
        if ($min > 0 || $max !== null) {
            $query->whereKey($prices->filter(fn (float $price): bool => $price >= $min && ($max === null || $price <= $max))->keys()->all());
        }
    }

    public function getSearchLeads(): array
    {
        return $this->makeSearchService()->getCachedLeads();
    }

    public function leadStatus(string $reason): string
    {
        return CheckFailureReason::tryFrom($reason)?->label() ?? __(match ($reason) {
            'unavailable' => 'Product unavailable',
            'unknown_availability' => 'Availability unconfirmed',
            'fetch_failed' => 'Page could not be verified',
            'non_offer_page', 'ambiguous_product', 'aggregate_or_multiple_offers' => 'Product mention or comparison',
            default => 'Price or availability unconfirmed',
        });
    }

    public function trackLead(string $key): void
    {
        $owner = auth()->id();
        abort_unless($owner && (! $this->productSource || $this->productSource->user_id === $owner), 403);
        $this->product ? Gate::authorize('update', $this->product) : Gate::authorize('create', Product::class);

        $search = $this->makeSearchService();
        $lead = collect($search->getCachedLeads())->first(fn (array $candidate): bool => ($candidate['kind'] ?? '') === 'offer'
            && hash('sha256', $candidate['url']) === $key);
        $url = $lead ? Url::trackPendingOffer(
            $lead['url'], $owner, $this->product?->id, $search->getLookupQuery(),
            observedOffer: $lead,
            notifyWhenAvailable: $this->isUnavailable($lead),
        ) : false;
        if (! $url) {
            Notification::make()->title(__('Unable to save this offer. Search again or add the URL to a product.'))->warning()->send();

            return;
        }

        $message = match (true) {
            $url->notify_when_available => __('Availability alert enabled'),
            $url->pending_offer_quote !== null => __('Offer saved'),
            $url->store_id === null => __('Offer saved. Waiting for the first price.'),
            default => __('URL added'),
        };
        Notification::make()->title($message)->success()->send();
        $this->redirect($url->product_url);
    }

    public function isUnavailable(array $lead): bool
    {
        return StockStatus::tryFrom((string) ($lead['availability'] ?? ''))?->isUnavailable() === true;
    }

    private function makeSearchService(): SearchService
    {
        return SearchService::new($this->searchQuery)->setProductSource($this->productSource)->forAdditionalStores($this->product);
    }

    public function reRenderTable(?string $searchQuery): void
    {
        $this->searchQuery = $searchQuery;

        $this->resetTable();
    }

    public function emptyRenderTable(): void
    {
        $this->searchQuery = null;

        $this->resetTable();
    }

    public static function variantDetails(array $identity): ?string
    {
        $parts = array_filter([
            $identity['size'] ?? null, $identity['color'] ?? null, $identity['capacity'] ?? null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    public static function tableColumns(): array
    {
        return [
            Tables\Columns\Layout\Split::make([

                Tables\Columns\Layout\Stack::make([
                    Tables\Columns\TextColumn::make('title')
                        ->label(__('Title'))
                        ->weight(FontWeight::Bold)
                        ->formatStateUsing(fn (string $state, UrlResearch $record): HtmlString => self::offerLink($record->url, $state)),
                    Tables\Columns\TextColumn::make('url')
                        ->label(__('Url'))
                        ->color('gray')
                        ->formatStateUsing(fn (string $state): HtmlString => self::offerLink($state, $state)),
                    Tables\Columns\TextColumn::make('variant_details')
                        ->label(__('Variant'))
                        ->color('gray')
                        ->getStateUsing(fn (UrlResearch $record): ?string => self::variantDetails($record->product_identity ?? [])),
                    Tables\Columns\TextColumn::make('product_identity.read_source')
                        ->label(__('Read via'))
                        ->formatStateUsing(fn (string $state): string => __('Read via :provider', ['provider' => $state])),
                ])->extraAttributes(['class' => 'min-w-0 w-full']),

                Tables\Columns\Layout\Stack::make([

                    Tables\Columns\TextColumn::make('price')
                        ->label(__('Price'))
                        ->weight(FontWeight::Bold)
                        ->formatStateUsing(fn (?float $state, UrlResearch $record): string => empty($state)
                            ? __('No price')
                            : CurrencyConverter::new()->offerPrice(
                                $state,
                                $record->price_currency ?? $record->store?->currency,
                                $record->store?->locale,
                                $record->verified_at,
                                auth()->user(),
                            )->text())
                        ->extraAttributes(['class' => 'md:text-right md:justify-end']),

                    Tables\Columns\TextColumn::make('availability')
                        ->label(__('Availability'))
                        ->formatStateUsing(fn () => __('In stock'))
                        ->badge()->color('success'),
                    Tables\Columns\TextColumn::make('verified_at')
                        ->label(__('Availability checked'))
                        ->since(),

                    Tables\Columns\TextColumn::make('store.name')
                        ->label(__('Store'))
                        ->color('gray')
                        ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(
                            filled($state) ? e($state) : e(__('Add store'))
                        ))
                        ->extraAttributes(['class' => 'md:text-right md:justify-end']),

                ])->extraAttributes(['class' => 'md:w-sm md:align-right md:pr-8'])->grow(false),

            ])->from('sm'),

        ];
    }

    public function refreshTable(): void
    {
        $this->getTableRecords()->fresh();
        $this->resetTable();
    }

    private static function offerLink(string $url, string $label): HtmlString
    {
        return new HtmlString('<a class="block min-w-0 break-all whitespace-normal" href="'.e($url).'" title="'.e($label).'" target="_blank" rel="noopener noreferrer">'.e($label).'</a>');
    }
}
