<?php

namespace App\Filament\Resources\TagResource\Pages;

use App\Filament\Actions\CreateAction;
use App\Filament\Pages\ListRecords;
use App\Filament\Resources\TagResource;

class ListTags extends ListRecords
{
    protected static string $resource = TagResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make('add_tag')
                ->label(fn (): string => __('Add tag'))
                ->resourceName('tag')->resourceUrl('create'),
        ];
    }
}
