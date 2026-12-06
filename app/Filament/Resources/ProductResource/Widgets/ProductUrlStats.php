<?php

namespace App\Filament\Resources\ProductResource\Widgets;

use App\Dto\PriceCacheDto;
use App\Dto\ProductPageDto;
use App\Dto\VariantFilterDto;
use App\Enums\CheckFailureReason;
use App\Enums\StockStatus;
use App\Filament\Concerns\HasIgnoreShippingFields;
use App\Filament\Forms\UrlSettingsFields;
use App\Filament\Forms\VariantFilterFields;
use App\Filament\Traits\HasLoadingMessage;
use App\Models\Product;
use App\Models\Url;
use App\Models\UrlResearch;
use App\Rules\StoreUrl;
use App\Services\CurrencyConverter;
use App\Services\OfferUrl;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Symfony\Component\Intl\Currencies;

class ProductUrlStats extends BaseWidget implements HasActions, HasForms
{
    use HasLoadingMessage;

    public function getLoadingMessage(): string
    {
        return __('Loading prices…');
    }

    use HasIgnoreShippingFields;
    use InteractsWithActions;
    use InteractsWithForms;

    protected static ?int $sort = 10;

    /**
     * The "Where to buy" table on the product Overview tab.
     *
     * @var view-string
     */
    protected static string $view = 'filament.resources.product-resource.widgets.where-to-buy';

    public Model|Product|null $record = null;

    protected static ?string $pollingInterval = null;

    /**
     * @var array<string, string>
     */
    protected $listeners = [
        PriceHistoryTable::UPDATED_EVENT => '$refresh',
    ];

    #[On('product-monitoring-refreshed')]
    public function refreshOffers(int $productId): void
    {
        if ($this->record?->getKey() === $productId) {
            $this->record->refresh();
        }
    }

    protected function getColumns(): int
    {
        return 1;
    }

    protected function getViewData(): array
    {
        /** @var Product $product */
        $product = $this->record;
        $page = ProductPageDto::fromProduct($product);
        $priced = collect([...$page->inStock, ...$page->outOfStock]);
        $pack = $priced->first(fn (array $row): bool => $row['cache']->hasPriceFactor());
        $unit = $pack ? $pack['cache']->getUnitOfMeasure() : null;
        $listings = $product->urls()->oldest('id')->get();
        $pending = $listings->whereNull('store_id');

        $viewer = auth()->user();
        $rows = $priced->map(function (array $row) use ($page, $viewer): array {
            $cache = $row['cache'];
            $unitPrice = $cache->displayPrice($viewer, originalFirst: true);
            $packPrice = $row['packPrice'] === null ? null : $cache->displayPrice($viewer, unit: false, originalFirst: true);

            return [
                ...$row,
                'stock' => $cache->getStockStatus(),
                'unitPrice' => $unitPrice->primary,
                'unitPriceEquivalent' => $unitPrice->secondary,
                'packPrice' => $packPrice?->primary,
                'packPriceEquivalent' => $packPrice?->secondary,
                'showCurrency' => $unitPrice->secondary === null
                    && ($unitPrice->currency === null || $unitPrice->currency === $cache->getCurrency())
                    && ! $cache->isConverted() && $page->showsCurrency($row),
                'priceTitle' => $unitPrice->hint,
                'packPriceTitle' => $packPrice?->hint,
                'checkReason' => $cache->getCheckFailureReason()?->label(),
            ];
        })->concat($this->pendingListingRows($product, $pending, $unit));

        return parent::getViewData() + [
            'page' => $page,
            'unit' => $unit,
            'rows' => $rows,
            'isGoodToBuy' => $page->card->isGoodToBuy && ! $page->mixedCurrencies,
            'ranked' => count($page->inStock) > 1 && ! $page->mixedCurrencies,
            'productAlertEnabled' => $product->notify_in_stock,
            'listingAlerts' => $listings->where('notify_when_available', true)->keyBy('id'),
        ];
    }

    private function pendingListingRows(Product $product, Collection $pending, ?string $unit): Collection
    {
        $research = UrlResearch::observationsFor($product->user_id, $pending->whereNull('variant')->pluck('url')->filter()->all());
        $converter = CurrencyConverter::new();
        $viewer = auth()->user();

        return $pending->map(function (Url $url) use ($research, $unit, $converter, $viewer): array {
            $key = OfferUrl::normalize((string) $url->url);
            $observation = $url->variant === null && $key !== null ? $research->get($key)?->offerObservation() : null;
            $stock = $url->getAvailabilityStatus() ?? StockStatus::tryFrom((string) ($observation['availability'] ?? ''));
            $quote = $url->pending_offer_quote ?? $observation;
            $currency = $quote['currency'] ?? '';
            $hasPrice = ($quote['price'] ?? 0) > 0 && Currencies::exists($currency);
            $factor = $unit ? ($url->price_factor ?: 1) : 1;
            $quoteDate = $quote['checked_at'] ?? null;
            $unitPrice = $hasPrice ? $converter->offerPrice($quote['price'] / $factor, $currency, date: $quoteDate, viewer: $viewer) : null;
            $packPrice = $hasPrice && $factor != 1 ? $converter->offerPrice((float) $quote['price'], $currency, date: $quoteDate, viewer: $viewer) : null;
            $checkedAt = $url->last_checked_at ?? ($quoteDate !== null ? Carbon::parse($quoteDate) : null);

            return [
                'url' => $url->url,
                'urlId' => $url->id,
                'store' => Url::normalizeHost((string) parse_url($url->url, PHP_URL_HOST)),
                'stock' => $stock,
                'cache' => null,
                'pack' => $url->variantLabel(),
                'unitPrice' => $unitPrice?->primary,
                'unitPriceEquivalent' => $unitPrice?->secondary,
                'packPrice' => $packPrice?->primary,
                'packPriceEquivalent' => $packPrice?->secondary,
                'currency' => $currency,
                'showCurrency' => false,
                'hasVisiblePrice' => $hasPrice,
                'priceTitle' => $unitPrice->hint ?? ($hasPrice ? __('Last price read from the store') : null),
                'packPriceTitle' => $packPrice?->hint,
                'delta30' => null,
                'delta30Tone' => 'flat',
                'sparkline' => null,
                'checkedAgo' => $checkedAt?->diffForHumans(syntax: CarbonInterface::DIFF_RELATIVE_TO_NOW, short: true),
                'stale' => $url->last_check_failed === true,
                'checkReason' => $url->last_check_failed ? ($url->last_check_reason?->label() ?? __('Check failed')) : null,
            ];
        });
    }

    protected function getStats(): array
    {
        /** @var Product $product */
        $product = $this->record;

        $products = $product->getPriceCache()
            ->map(function (PriceCacheDto $cache, $idx) use ($product) {
                return ProductUrlStat::make(
                    '@ '.$cache->getStoreName().($idx === 0 ? ' (Lowest price)' : ''),
                    $cache->displayPrice(auth()->user())->text()
                )->setPriceCache($idx, $cache, $product);
            })->values();

        return $products->toArray();
    }

    public function deleteAction(): Action
    {
        return Action::make('delete')
            ->label(__('Delete listing'))
            ->iconButton()
            ->tooltip(__('Delete listing'))
            ->size('sm')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation(true)
            ->modalHeading(function (array $arguments): string {
                $store = $this->findProductUrl($arguments['url'] ?? null)?->store?->name;

                return $store ? __('Delete the :store listing?', ['store' => $store]) : __('Delete this listing?');
            })
            ->modalDescription(function (array $arguments): string {
                $count = $this->findProductUrl($arguments['url'] ?? null)?->prices()->count() ?? 0;

                return trans_choice('Its :count recorded price is deleted too.|Its :count recorded prices are deleted too.', $count, ['count' => $count]);
            })
            ->modalSubmitActionLabel(__('Delete listing'))
            ->action(function ($arguments) {
                $url = $this->findProductUrl($arguments['url'] ?? null);
                if (! $url) {
                    Notification::make('deleted_url_missing')
                        ->title(__('Listing not found'))
                        ->danger()
                        ->send();

                    return null;
                }

                $backUrl = $url->product?->view_url;
                $url->delete();

                Notification::make('deleted_url')
                    ->title(__('Listing deleted'))
                    ->success()
                    ->send();

                if ($backUrl) {
                    return redirect($backUrl);
                }
            });
    }

    public function fetchAction(): Action
    {
        return Action::make('fetch')
            ->label(__('Check now'))
            ->iconButton()
            ->tooltip(__('Check now'))
            ->size('sm')
            ->color('gray')
            ->icon('heroicon-o-arrow-path')
            ->action(function ($arguments) {
                try {
                    $url = $this->findProductUrl($arguments['url'] ?? null);
                    if (! $url) {
                        return null;
                    }
                    $backUrl = $url->product?->view_url;

                    if ($url->updatePrice() === null) {
                        Notification::make('fetch_url_failed')
                            ->title(match ($url->last_check_reason) {
                                CheckFailureReason::PriceBelowRange, CheckFailureReason::PriceAboveRange => __('The check failed. The price was outside this product\'s price range, so it was not saved.'),
                                null => __('The check failed. No price was found on the page.'),
                                default => $url->last_check_reason->label(),
                            })
                            ->warning()->send();
                    } else {
                        Notification::make('fetch_url')
                            ->title(__('Prices updated'))
                            ->success()->send();
                    }

                    if ($backUrl) {
                        return redirect($backUrl);
                    }
                } catch (Exception $e) {
                    Notification::make('festch_url_failed')
                        ->title(__('Couldn\'t fetch the product, refer to logs'))
                        ->danger()->send();
                }

            });
    }

    /**
     * One of this product's URLs. The id comes from the browser, so it is only looked up
     * among this product's URLs.
     */
    protected function findProductUrl(mixed $id): ?Url
    {
        /** @var ?Product $product */
        $product = $this->record;

        /** @var ?Url */
        return $id === null ? null : $product?->urls()->find($id);
    }

    public function stockAlertAction(): Action
    {
        return Action::make('stockAlert')->action(function (array $arguments): void {
            $url = $this->findProductUrl($arguments['url'] ?? null);
            if (! $url || ! $url->product) {
                return;
            }
            Gate::authorize('update', $url->product);

            $enabled = (bool) ($arguments['enabled'] ?? false);
            if (! $url->setAvailabilityAlert($enabled)) {
                Notification::make()->title(__('Availability alerts cover all monitored offers'))->info()->send();
                return;
            }

            $this->dispatch(ProductNotifications::AVAILABILITY_UPDATED_EVENT)->to(ProductNotifications::class);
            Notification::make()->title($enabled ? __('Availability alert enabled') : __('Availability alert disabled'))->success()->send();
        });
    }

    public function editAction(): Action
    {
        return Action::make('edit')
            ->label(__('Edit listing'))
            ->iconButton()
            ->tooltip(__('Edit listing'))
            ->size('sm')
            ->color('gray')
            ->icon('heroicon-o-pencil-square')
            ->modalSubmitActionLabel(__('Save'))
            ->databaseTransaction()
            ->fillForm(function ($arguments) {
                $url = $this->findProductUrl($arguments['url'] ?? null);

                if (! $url) {
                    return [];
                }

                return [
                    'url' => $url->url,
                    'price_factor' => $url->price_factor,
                    'variant' => $url->variant,
                    'ignore_shipping' => $url->ignore_shipping,
                ];
            })
            ->form(fn (array $arguments): array => [
                TextInput::make('url')
                    ->label(__('URL'))
                    ->required()
                    ->rules(fn (Get $get): array => [StoreUrl::forVariant((array) $get('variant'))])
                    ->live(onBlur: true)
                    ->afterStateUpdated(VariantFilterFields::resetOnUrlChange()),
                UrlSettingsFields::moreSettings([
                    UrlSettingsFields::priceFactor(),
                    VariantFilterFields::make(),
                    ...self::makeIgnoreShippingFields($this->findProductUrl($arguments['url'] ?? null)),
                ]),
            ])
            ->action(function (Action $action, $arguments, $data) {
                $url = $this->findProductUrl($arguments['url'] ?? null);

                if (! $url) {
                    Notification::make('url_not_found')
                        ->title(__('URL not found on this product'))
                        ->danger()
                        ->send();

                    return;
                }

                $variant = $data['variant'] ?? null;
                $wasIgnoringShipping = self::prepareIgnoreShipping($url, $data);

                // A new variant is applied with a new URL, so the new page is scraped for
                // it, and its stock is a fresh baseline rather than a stock change.
                if (trim($data['url']) !== $url->url) {
                    $variantChanged = $url->variantDiffers($variant);
                    $url->variant = VariantFilterDto::fromArray($variant)?->toArray();

                    if (! $url->changeUrl($data['url'], silentStockChange: $variantChanged)) {
                        Notification::make('url_update_failed')
                            ->title(__('Unable to resolve a store or price for this URL'))
                            ->danger()
                            ->send();

                        // Keep the form open with the user's input.
                        $action->halt();
                    }
                } elseif (! $url->changeVariant($variant)) {
                    // Nothing was changed. Keep the form open with the selection, rather
                    // than save the rest and report success.
                    UrlsTableWidget::notifyVariantNotFound();
                    $action->halt();
                }

                $url->syncStoredPricesForCurrentFactor((float) $data['price_factor']);
                self::saveIgnoreShipping($url, $data, $wasIgnoringShipping);

                Notification::make('url_updated')
                    ->title(__('URL updated'))
                    ->success()
                    ->send();

                $backUrl = $url->product?->view_url;
                if ($backUrl) {
                    return redirect($backUrl);
                }
            });
    }

    public function viewAction(): Action
    {
        return Action::make('buy')
            ->size('sm')
            ->color('gray')
            ->icon('heroicon-o-shopping-bag')
            ->outlined(false)
            ->url(fn ($arguments) => $arguments['url'])
            ->openUrlInNewTab();
    }
}
