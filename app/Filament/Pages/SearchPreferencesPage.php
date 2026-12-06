<?php

namespace App\Filament\Pages;

use App\Enums\VariantSizeSystem;
use App\Filament\Resources\ProductResource;
use App\Services\SearchPreferences;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SearchPreferencesPage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string $view = 'filament.pages.search-preferences';
    protected static ?string $slug = 'search-preferences';
    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';
    protected static ?int $navigationSort = 90;

    public ?array $data = [];

    public static function getNavigationLabel(): string { return __('Search preferences'); }
    public static function getNavigationGroup(): ?string { return __('Account'); }
    public function getTitle(): string { return __('Search preferences'); }

    public function mount(): void
    {
        abort_unless(auth()->check(), 403);
        $this->form->fill(SearchPreferences::forUser(auth()->id())->toArray());
    }

    public function form(Form $form): Form
    {
        return $form->statePath('data')->schema([
            Section::make(__('Search engines'))
                ->description(__('Search by product name or offer URL. Your choices apply to manual searches and automatic monitoring.'))
                ->schema([
                    CheckboxList::make('providers')->label(__('Where to search'))
                        ->options(SearchPreferences::providerOptions())->required()->minItems(1)
                        ->rules(['array'])->nestedRecursiveRules([Rule::in(array_keys(SearchPreferences::providerOptions()))]),
                ]),
            Section::make(__('Search area'))->columns(2)->schema([
                Select::make('countries')->label(__('Countries to search'))
                    ->options(['ALL' => __('All available countries')] + SearchPreferences::countryOptions())
                    ->multiple()->searchable()->preload()->required()->minItems(1)->maxItems(count(SearchPreferences::countryOptions()) + 1)
                    ->nestedRecursiveRules([Rule::in(['ALL', ...array_keys(SearchPreferences::countryOptions())])]),
                Select::make('primary_country')->label(__('Search this country first'))->nullable()->searchable()
                    ->options(SearchPreferences::countryOptions())->placeholder(__('No country priority'))
                    ->rules([Rule::in(array_keys(SearchPreferences::countryOptions()))]),
                Select::make('language')->label(__('Search language'))->options(SearchPreferences::languageOptions())
                    ->required()->rules([Rule::in(array_keys(SearchPreferences::languageOptions()))]),
            ]),
            Section::make(__('Sizes'))->schema([
                Select::make('variant_size_system')->label(__('Preferred size system'))
                    ->options(VariantSizeSystem::options())->required()
                    ->rules([Rule::in(array_keys(VariantSizeSystem::options()))])
                    ->helperText(__('When a store gives the same variant in several size systems, show your preferred label first.')),
            ]),
            Section::make(__('Optional exclusions'))
                ->description(__('No words or stores are excluded by default. Add only the exclusions you want for your account.'))
                ->schema([
                    TagsInput::make('excluded_terms')->view('filament.forms.search-tags-input')->label(__('Hide results containing these words'))
                        ->placeholder(__('Add a word or phrase'))->rules(['array', 'max:50'])->nestedRecursiveRules(['string', 'max:100']),
                    TagsInput::make('excluded_domains')->view('filament.forms.search-tags-input')->label(__('Hide results from these domains'))
                        ->placeholder(__('Add a domain'))->rules(['array', 'max:50'])
                        ->nestedRecursiveRules(['string', 'max:253', 'regex:/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}$/']),
                ]),
            Section::make(__('Monitoring defaults'))
                ->description(__('These defaults apply to new products. You can change the schedule and alerts separately for each product.'))
                ->schema([
                    Toggle::make('monitoring_enabled')->label(__('Automatically find offers for new products'))->rules(['boolean']),
                    Select::make('monitoring_interval')->label(__('Default check frequency'))
                        ->options(array_map(fn ($label) => __($label), ProductResource::REFRESH_INTERVALS))->native()->required()
                        ->rules(['integer', Rule::in(array_keys(ProductResource::REFRESH_INTERVALS))]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(auth()->check(), 403);
        $values = $this->form->getState();
        if (in_array('ALL', $values['countries'], true)) { $values['countries'] = ['ALL']; }
        if (filled($values['primary_country'] ?? null) && ! in_array('ALL', $values['countries'], true)
            && ! in_array($values['primary_country'], $values['countries'], true)) {
            throw ValidationException::withMessages(['data.primary_country' => __('Choose a priority country from your selected countries.')]);
        }
        foreach (['excluded_terms', 'excluded_domains'] as $field) {
            $values[$field] = array_values(array_unique(array_filter(array_map('trim', $values[$field] ?? []))));
        }
        $values['excluded_domains'] = array_map('strtolower', $values['excluded_domains']);
        $values['monitoring_interval'] = (int) $values['monitoring_interval'];
        auth()->user()->forceFill(['search_preferences' => $values])->save();
        $this->form->fill((new SearchPreferences($values))->toArray());
        Notification::make()->title(__('Search preferences saved'))->success()->send();
    }
}
