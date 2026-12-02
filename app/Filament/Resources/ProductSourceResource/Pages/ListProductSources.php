<?php

namespace App\Filament\Resources\ProductSourceResource\Pages;

use App\Enums\Icons;
use App\Filament\Pages\ListRecords;
use App\Filament\Resources\ProductSourceResource;
use Filament\Actions;

class ListProductSources extends ListRecords
{
    protected static string $resource = ProductSourceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label(fn (): string => __('Add product source'))
                ->color('gray')
                ->icon(Icons::Add->value),
        ];
    }
}
