<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Actions\CreateAction;
use App\Filament\Pages\ListRecords;
use App\Filament\Resources\UserResource;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected function authorizeAccess(): void
    {
        abort_unless(static::getResource()::canViewAny(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make('add_user')
                ->label(fn (): string => __('Add user'))
                ->resourceName('user')->resourceUrl('create'),
        ];
    }
}
