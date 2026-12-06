<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\CurrencyConverter;
use App\Services\Helpers\CurrencyHelper;
use App\Services\Helpers\LocaleHelper;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Form;
use Filament\Forms\Get;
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
        $user = auth()->user();
        $currencies = LocaleHelper::getAllCurrencyLocalesAsOptions([$user?->primary_currency, $user?->secondary_currency]);

        return $form->statePath('data')->schema([
            Section::make(__('Offer prices'))
                ->description(__('Use your currencies for offers, price history and alerts. When the main rate is missing, we use the additional currency or the store price.').' '.__(
                    'Your account uses exchange rates from :source.', ['source' => CurrencyConverter::new()->provider()->getLabel()],
                ))
                ->columns(2)
                ->schema([
                    Select::make('primary_currency')
                        ->label(__('Main currency'))
                        ->options($currencies)
                        ->optionsLimit(count($currencies))
                        ->searchable()
                        ->live()
                        ->helperText(fn (Get $get): ?string => $this->rateHint($get('primary_currency')))
                        ->required()
                        ->rule(Rule::in(array_keys($currencies))),
                    Select::make('secondary_currency')
                        ->label(__('Additional currency'))
                        ->options($currencies)
                        ->optionsLimit(count($currencies))
                        ->searchable()
                        ->live()
                        ->helperText(fn (Get $get): ?string => $this->rateHint($get('secondary_currency')))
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

        CurrencyConverter::new()->requestMissingRates([$user->primary_currency, $user->secondary_currency]);
        Notification::make()->title(__('Currency preferences saved'))->success()->send();
    }

    private function rateHint(mixed $currency): ?string
    {
        $converter = CurrencyConverter::new();

        return is_string($currency) && filled($currency) && $converter->rate($currency) === null
            ? __('No saved :currency rate from :source.', ['currency' => $currency, 'source' => $converter->provider()->getLabel()])
            : null;
    }
}
