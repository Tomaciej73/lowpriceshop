<?php

namespace App\Filament\Resources\ProductResource\Actions;

use App\Actions\CreateProductAction;
use App\Actions\CreateStoreAction;
use App\Enums\Icons;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\Url;
use App\Models\UrlResearch;
use App\Models\Store;
use App\Services\AutoCreateStore;
use App\Services\SearchOfferVerifier;
use App\Services\SearchService;
use Filament\Notifications\Notification;
use Exception;
use Filament\Actions\Concerns\CanCustomizeProcess;
use Filament\Tables\Actions\BulkAction;
use Illuminate\Database\Eloquent\Collection;

class AddSearchResultUrlBulkAction extends BulkAction
{
    use CanCustomizeProcess;

    protected ?Product $product = null;

    protected ?string $searchQuery = null;
    protected ?ProductSource $productSource = null;

    public static function getDefaultName(): ?string
    {
        return 'add_urls';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('New product with selected urls'));

        $this->icon(Icons::Add->value);

        $this->color('primary');

        $this->action(function (): void {
            $search = SearchService::new($this->searchQuery)->setProductSource($this->productSource)->forAdditionalStores($this->product);
            $searchQuery = $search->getLookupQuery();
            $product = $this->product;
            $succeeded = false;

            $this->process(static function (Collection $records) use ($search, $searchQuery, &$product, &$succeeded) {
                $image = null;
                $createdProduct = false;

                if ($records->isEmpty()) {
                    return;
                }

                // Stock can change while the result table is open. Do not trust a
                // checked checkbox or a previous cached price at the point of adding.
                $records = $records->filter(function (UrlResearch $record) use ($search): bool {
                    try {
                        $verified = app(SearchOfferVerifier::class)->verifyUrl($record->url);
                        $record->fill(\Illuminate\Support\Arr::only($verified, [
                            'title', 'price', 'price_currency', 'availability', 'verified_offer',
                            'verified_at', 'verification_version', 'verification_reason', 'strategies', 'image', 'product_identifiers', 'product_identity',
                        ]))->save();
                        return $record->verified_offer && $search->matchesIdentity((string) $record->title, $record->product_identifiers ?? [], data_get($record->product_identity, 'part_number'))
                            && $search->preferences()->allowsResult((string) $record->title, $record->url);
                    } catch (\Throwable $error) {
                        $record->update(['verified_offer' => false, 'verification_reason' => 'recheck_failed']);
                        logger()->warning('Nie potwierdzono oferty przed dodaniem produktu.', ['event' => 'search.offer_recheck_failed', 'url_id' => $record->id, 'error_type' => $error::class]);
                        return false;
                    }
                });
                if ($records->isEmpty()) {
                    Notification::make()->title(__('No available offers could be confirmed. Please search again.'))->warning()->send();
                    return;
                }

                if (! $product) {
                    try {
                        /** @var Product $product */
                        $product = call_user_func(new CreateProductAction, [
                            'title' => $searchQuery,
                        ]);
                        $createdProduct = true;
                    } catch (Exception $e) {
                        logger()->error('Nie udało się utworzyć produktu z wyszukiwania: '.$e->getMessage(), [
                            'search_query' => $searchQuery,
                        ]);

                        return;
                    }
                }

                /** @pun-ignore-next-line analyse/types/argument */
                $records->each(function (UrlResearch $result) use ($product, &$image, &$succeeded) {
                    try {
                        if (! Store::query()->domainFilter((string) parse_url($result->url, PHP_URL_HOST))->exists()) {
                            $attributes = AutoCreateStore::buildAttributes($result->url, $result->strategies, auth()->id());
                            data_set($attributes, 'settings.locale_settings.currency', $result->price_currency);
                            (new CreateStoreAction)($attributes);
                        }
                        // Create url and pass the product id and user id.
                        $url = Url::createFromUrl($result->url, $product->getKey(), auth()->id(), true);

                        if ($url) {
                            $succeeded = true;
                            // Set the product image to the first url that has an image.
                            $resultImage = data_get($result->toArray(), 'image');
                            if (! empty($resultImage) && empty($image)) {
                                $image = $resultImage;
                            }
                        }
                    } catch (Exception $e) {
                        logger()->warning('Nie udało się utworzyć adresu URL: '.$e->getMessage(), [
                            'url' => $result->url,
                            'product_id' => $product->getKey(),
                        ]);
                    }
                });

                if (! $succeeded) {
                    if ($createdProduct) {
                        $product->delete();
                        $product = null;
                    }
                    Notification::make()->title(__('The offers could not be added. Please try again.'))->danger()->send();
                    return;
                }

                if ($image && empty($product->image)) {
                    $product->update(['image' => $image]);
                }
            });

            if ($product && $succeeded) {
                $this->redirect($product->view_url);
            }

            if ($product && $succeeded) {
                $this->success();
            }
        });

        $this->deselectRecordsAfterCompletion();
    }

    public function withSearchQuery(?string $searchQuery): self
    {
        $this->searchQuery = $searchQuery;

        return $this;
    }

    public function withProduct(?Product $product): self
    {
        $this->product = $product;

        if ($product) {
            $this->label(__('Add selected urls to this product'));
        }

        return $this;
    }

    public function withProductSource(?ProductSource $productSource): self
    {
        $this->productSource = $productSource;

        return $this;
    }
}
