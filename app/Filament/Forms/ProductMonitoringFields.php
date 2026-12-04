<?php

namespace App\Filament\Forms;

use App\Filament\Resources\ProductResource;
use App\Services\SearchPreferences;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Get;
use Filament\Forms\Set;

class ProductMonitoringFields
{
    public static function make(bool $withFrequency = false): Section
    {
        $fields = [
            Toggle::make('auto_discovery_enabled')->label(__('Automatically find offers in other stores'))
                ->default(fn (): bool => (bool) config('product_discovery.enabled') && (bool) SearchPreferences::forUser(auth()->id())->get('monitoring_enabled'))->live()
                ->helperText(__('Search engines and your enabled product sources are checked periodically. Verified matching offers are added automatically.'))
                ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                    if ($state && ! $get('refresh_interval')) { $set('refresh_interval', (int) SearchPreferences::forUser(auth()->id())->get('monitoring_interval')); }
                }),
            TextInput::make('discovery_query')->label(__('Search phrase or EAN'))
                ->nullable()->maxLength(255)->visible(fn (Get $get): bool => (bool) $get('auto_discovery_enabled'))
                ->helperText(__('Leave empty to use the product name. Specify the exact model and variant, or use its EAN.')),
        ];
        if ($withFrequency) {
            $fields[] = Select::make('refresh_interval')->label(__('Check frequency'))
                ->options(array_map(fn ($label) => __($label), ProductResource::REFRESH_INTERVALS))
                ->default(fn (): int => (int) SearchPreferences::forUser(auth()->id())->get('monitoring_interval'))->native()
                ->helperText(__('The interval applies to tracked prices. New offers are searched no more often than once an hour.'));
        }
        return Section::make(__('Internet monitoring'))->schema($fields)
            ->description(__('Start with an offer link or the product name. Both methods enable monitoring across stores.'));
    }
}
