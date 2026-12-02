<?php

namespace App\Filament\Resources\ApiKeyResource\Pages;

use App\Filament\Pages\ListRecords;
use App\Filament\Resources\ApiKeyResource;
use Filament\Actions\CreateAction;

class ListApiKeys extends ListRecords
{
    protected static string $resource = ApiKeyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('Create API key')),
        ];
    }
}
