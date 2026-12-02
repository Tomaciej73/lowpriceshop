<?php

namespace App\Filament\Resources\NotificationHistoryResource\Pages;

use App\Filament\Pages\ListRecords;
use App\Filament\Resources\NotificationHistoryResource;
use Filament\Actions\Action;

class ListNotifications extends ListRecords
{
    protected static string $resource = NotificationHistoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('markAllRead')
                ->label(__('Mark all as read'))
                ->icon('heroicon-m-check')
                ->color('gray')
                ->visible(fn () => auth()->user()?->unreadNotifications()
                    ->whereIn('type', array_keys(NotificationHistoryResource::typeMeta()))
                    ->exists())
                ->action(fn () => auth()->user()?->unreadNotifications()
                    ->whereIn('type', array_keys(NotificationHistoryResource::typeMeta()))
                    ->update(['read_at' => now()])),
        ];
    }
}
