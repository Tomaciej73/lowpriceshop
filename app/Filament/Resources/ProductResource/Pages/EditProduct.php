<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Enums\AvailabilityAlertScope;
use App\Enums\Icons;
use App\Filament\Actions\BaseAction;
use App\Filament\Resources\ProductResource;
use App\Filament\Traits\HasPhoneFormBar;
use App\Models\Product;
use App\Services\Helpers\CurrencyHelper;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class EditProduct extends EditRecord
{
    use HasPhoneFormBar;

    protected static string $resource = ProductResource::class;

    /**
     * Scraped titles run long. The heading is clamped to two lines, as on the
     * product page, so it does not push the form down. The full title shows on hover.
     */
    public function getHeading(): string|Htmlable
    {
        /** @var Product $product */
        $product = $this->getRecord();

        return new HtmlString(sprintf(
            '<span class="max-w-3xl line-clamp-2" title="%s">%s</span>',
            e($product->title),
            e(__('Edit :title', ['title' => $product->title])),
        ));
    }

    protected function formHeaderActions(): array
    {
        return [
            ProductResource\Actions\AddUrlAction::make(),
            BaseAction::make('view')->icon(Icons::View->value)
                ->label(__('View'))
                ->resourceName('product')
                ->resourceUrl('view', $this->record),
            Actions\DeleteAction::make()->icon(Icons::Delete->value),
        ];
    }

    /**
     * The URLs tab embeds a table with its own modal forms inside the edit form.
     * The browser closes the edit form at the first nested </form>, so the Save
     * button is then outside it. The form attribute links the button to the edit
     * form by its id, so a click still submits it.
     */
    protected function getSaveFormAction(): Actions\Action
    {
        return parent::getSaveFormAction()->formId('form');
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Product $product */
        $product = $this->getRecord();
        $data['availability_alert_scope'] = $product->availabilityAlertScope()->value;
        $data['availability_alert_urls'] = $product->urls()->where('notify_when_available', true)->pluck('id')
            ->map(strval(...))->all();

        $preferredCurrency = auth()->user()?->primary_currency ?? CurrencyHelper::getCurrency();
        $data['notify_price_currency'] = $product->notify_price === null ? $preferredCurrency : $product->targetPriceCurrency();
        $data['price_range_currency'] = $product->ignore_price_below === null && $product->ignore_price_above === null
            ? $preferredCurrency : $product->priceRangeCurrency();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Product $record */
        $scope = AvailabilityAlertScope::tryFrom((string) Arr::pull($data, 'availability_alert_scope'));
        $selected = collect(Arr::pull($data, 'availability_alert_urls', []))->map(strval(...))->unique();
        if ($scope === null) {
            throw ValidationException::withMessages(['data.availability_alert_scope' => __('Choose an availability alert scope.')]);
        }

        $record->withPriceHistoryLock(function (Product $product) use ($data, $scope, $selected): void {
            $product->update([...$data, 'notify_in_stock' => $scope === AvailabilityAlertScope::All]);
            if ($scope === AvailabilityAlertScope::All) {
                return;
            }

            $listings = $product->urls()->get();
            if ($scope === AvailabilityAlertScope::Selected
                && ($selected->isEmpty() || $selected->diff($listings->modelKeys())->isNotEmpty())) {
                throw ValidationException::withMessages(['data.availability_alert_urls' => __('Select offers tracked for this product.')]);
            }

            foreach ($listings as $listing) {
                $enabled = $scope === AvailabilityAlertScope::Selected && $selected->containsStrict((string) $listing->getKey());
                if ($listing->notify_when_available !== $enabled) {
                    $listing->saveAvailabilityAlert($enabled, $product->user_id);
                }
            }
        });

        return $record->refresh();
    }

    protected function afterSave(): void
    {
        /** @var Product $product */
        $product = Product::find($this->record->getKey());

        $product->tags()->sync($this->data['tags']);
        $product->updatePriceCache();
        // The target tracker in the insights uses the alert price, so rebuild it too.
        $product->updateInsightsCache();
    }
}
