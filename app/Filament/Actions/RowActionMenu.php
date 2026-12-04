<?php

namespace App\Filament\Actions;

use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;

/**
 * The one "Actions" menu at the end of each table row. Every list table uses
 * it, so each row offers its actions in the same place and the same way.
 */
class RowActionMenu
{
    /**
     * @param  array<int, Action|ActionGroup>  $actions
     */
    public static function make(array $actions): ActionGroup
    {
        return ActionGroup::make($actions)
            ->label(__('Actions'))
            ->extraAttributes(fn ($record): array => ['aria-label' => __('Actions for :name', [
                'name' => $record?->getAttribute('name') ?? $record?->getAttribute('title') ?? '#'.$record?->getKey(),
            ])])
            ->icon('heroicon-m-ellipsis-horizontal')
            ->color('gray');
    }
}
