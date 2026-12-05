<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Helpers\LocaleHelper;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\Rule;

class CurrencyPreferencesPage extends Page
{
    protected static string $view = 'filament.pages.currency-preferences';

    protected static ?string $slug = 'currency-preferences';

    protected static ?string $navigationIcon = 'heroicon-o-currency-dollar';

    protected static ?int $navigationSort = 91;

    public array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('My currencies');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Account');
    }

    public function getTitle(): string
    {
        return __('My currencies');
    }

    public function mount(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $this->form->fill([
            'primary_currency' => $user->primary_currency ?? CurrencyHelper::getCurrency(),
            'secondary_currency' => $user->secondary_currency,
        ]);
    }

    public function form(Form $form): Form
    {
        $currencies = LocaleHelper::getAllCurrencyLocalesAsOptions();

        return $form->statePath('data')->schema([
            Section::make(__('Offer prices'))
                ->description(__('See offers in your main currency with a second amount in brackets. Offer prices use saved exchange rates when available.'))
                ->columns(2)
                ->schema([
                    Select::make('primary_currency')
                        ->label(__('Main currency'))
                        ->options($currencies)
                        ->searchable()
                        ->required()
                        ->rule(Rule::in(array_keys($currencies))),
                    Select::make('secondary_currency')
                        ->label(__('Additional currency'))
                        ->options($currencies)
                        ->searchable()
                        ->placeholder(__('Show one currency'))
                        ->rules(['nullable', 'different:data.primary_currency', Rule::in(array_keys($currencies))]),
                ]),
        ]);
    }

    public function save(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        $values = $this->form->getState();
        $user->forceFill([
            'primary_currency' => $values['primary_currency'],
            'secondary_currency' => $values['secondary_currency'] ?? null,
        ])->save();

        Notification::make()->title(__('Currency preferences saved'))->success()->send();
    }
}
