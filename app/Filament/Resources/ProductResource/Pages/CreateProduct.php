<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Filament\Traits\HasPhoneFormBar;
use App\Models\Tag;
use App\Models\Url;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateProduct extends CreateRecord
{
    use HasPhoneFormBar;

    protected static string $resource = ProductResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $url = data_get($data, 'url');
        $productId = data_get($data, 'product_id');

        if (blank($url)) {
            $product = (new \App\Actions\CreateProductAction)([
                'title' => $data['title'],
                'auto_discovery_enabled' => (bool) ($data['auto_discovery_enabled'] ?? \App\Services\SearchPreferences::forUser(auth()->id())->get('monitoring_enabled')),
                'discovery_query' => $data['discovery_query'] ?? null,
                'refresh_interval' => $data['refresh_interval'] ?? \App\Services\SearchPreferences::forUser(auth()->id())->get('monitoring_interval'),
            ]);
            $ids = Tag::where('user_id', auth()->id())->whereIn('id', (array) ($data['tags'] ?? []))->pluck('id');
            $product->tags()->syncWithoutDetaching($ids);
            return $product;
        }

        $urlModel = Url::createFromUrl(
            url: $url,
            productId: $productId,
            userId: auth()->id(),
            createStore: data_get($data, 'create_store', false),
            priceFactor: (float) data_get($data, 'price_factor', 1),
            variant: data_get($data, 'variant'),
            allowPending: filled($productId) || filled($data['title'] ?? null),
            pendingTitle: $data['title'] ?? null,
        );

        if ($urlModel === false) {
            throw ValidationException::withMessages([
                'url' => __('Unable to create product from this URL'),
            ]);
        }

        $product = $urlModel->product;
        if (! $productId) {
            $attributes = \Illuminate\Support\Arr::only($data, ['auto_discovery_enabled', 'discovery_query', 'refresh_interval']);
            if (filled($data['title'] ?? null)) { $attributes['title'] = $data['title']; }
            $product->fill($attributes)->save();
        }

        // Scope submitted tag IDs to the current user's own tags: the select only
        // offers the user's tags, but a tampered request could submit arbitrary IDs.
        $tagIds = Tag::query()
            ->where('user_id', auth()->id())
            ->whereIn('id', (array) data_get($data, 'tags', []))
            ->pluck('id')
            ->all();

        if ($tagIds !== []) {
            $product->tags()->syncWithoutDetaching($tagIds);
        }

        return $product;
    }

    protected function afterCreate(): void
    {
        if ($this->record->auto_discovery_enabled) {
            \App\Jobs\DiscoverProductOffersJob::dispatch((int) $this->record->id)->afterCommit();
        }
    }

    protected function getRedirectUrl(): string
    {
        return ProductResource::getUrl('view', ['record' => $this->record]);
    }

    public function getFooterWidgetsColumns(): int|array
    {
        return 1;
    }

    protected function getFooterWidgets(): array
    {
        return [
            ProductResource\Widgets\CreateViaSearchForm::class,
        ];
    }
}
