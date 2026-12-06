<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Enums\AvailabilityAlertScope;
use App\Enums\Icons;
use App\Filament\Actions\BaseAction;
use App\Filament\Resources\ProductResource;
use App\Filament\Traits\HasPhoneFormBar;
use App\Models\Product;
use App\Services\CurrencyConverter;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class EditProduct extends EditRecord
{
    use HasPhoneFormBar;

    protected static string $resource = ProductResource::class;

    private const array PRICE_FIELDS = ['notify_price', 'ignore_price_below', 'ignore_price_above'];

    #[Locked]
    public array $priceInput = [];

    public function priceInputCurrency(): string
    {
        return $this->priceInput['currency'] ?? CurrencyConverter::new()->targetCurrency();
    }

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

        $converter = CurrencyConverter::new();
        $base = $converter->targetCurrency();
        $currency = $converter->comparisonCurrency(auth()->user(), [$base]) ?? $base;
        $rate = $converter->rate($currency) ?? 1.0;
        foreach (self::PRICE_FIELDS as $field) {
            if ($currency !== $base && isset($data[$field])) {
                $data[$field] = round((float) $data[$field] / $rate, 6);
            }
        }
        $this->priceInput = ['currency' => $currency, 'base' => $base, 'rate' => $rate, 'initial' => Arr::only($data, self::PRICE_FIELDS)];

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

        foreach (Arr::only($data, self::PRICE_FIELDS) as $field => $value) {
            $amount = filled($value) ? (float) $value : null;
            $initial = $this->priceInput['initial'][$field] ?? null;
            if ($amount === ($initial === null ? null : (float) $initial)) {
                unset($data[$field]);
            } elseif ($amount !== null) {
                if ($this->priceInput['base'] !== CurrencyConverter::new()->targetCurrency()) {
                    throw ValidationException::withMessages(['data.'.$field => __('The base currency changed. Reopen this form to edit the amount.')]);
                }
                $data[$field] = $amount * $this->priceInput['rate'];
            }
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
