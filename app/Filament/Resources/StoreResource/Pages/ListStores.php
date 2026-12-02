<?php

namespace App\Filament\Resources\StoreResource\Pages;

use App\Filament\Pages\ListRecords;
use App\Filament\Resources\StoreResource;

class ListStores extends ListRecords
{
    protected static string $resource = StoreResource::class;

    public function getSubheading(): ?string
    {
        return __('Stores contain reusable rules for reading product data from a domain. When you add a product URL, the application attempts to detect these rules automatically. Edit the store if detection fails or the website changes.');
    }

    protected function getHeaderActions(): array
    {
        return [
            StoreResource\Actions\ImportStoreAction::make(),
            StoreResource\Actions\CreateAction::make(),
        ];
    }
}
