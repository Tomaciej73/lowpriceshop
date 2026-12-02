<?php

namespace App\Filament\Pages;

use Filament\Resources\Pages\ListRecords as BaseListRecords;
use Livewire\Attributes\Session;
use Livewire\WithoutUrlPagination;

abstract class ListRecords extends BaseListRecords
{
    use WithoutUrlPagination;

    // Override Filament's URL attributes. Input stays in Livewire POST requests;
    // Filament's session persistence restores searches, filters and sorting.
    public bool $isTableReordering = false;

    public ?array $tableFilters = null;

    public ?string $tableGrouping = null;

    public ?string $tableGroupingDirection = null;

    public $tableSearch = '';

    public ?string $tableSortColumn = null;

    public ?string $tableSortDirection = null;

    #[Session]
    public ?string $activeTab = null;

    public $defaultTableAction = null;

    public $defaultTableActionArguments = null;

    public $defaultTableActionRecord = null;
}
