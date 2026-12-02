<?php

namespace App\Filament\Resources\LogMessageResource\Pages;

use App\Filament\Pages\ListRecords;
use App\Filament\Resources\LogMessageResource;

class ListLogMessages extends ListRecords
{
    protected static string $resource = LogMessageResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
