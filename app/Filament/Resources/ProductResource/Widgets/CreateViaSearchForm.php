<?php

namespace App\Filament\Resources\ProductResource\Widgets;

use App\Enums\Icons;
use App\Filament\Concerns\InteractsWithSearchProgress;
use App\Filament\Resources\ProductResource;
use App\Filament\Traits\HasLoadingMessage;
use App\Jobs\CacheSearchResults;
use App\Models\Product;
use App\Services\Helpers\IntegrationHelper;
use App\Services\SearchService;
use Carbon\Carbon;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Gate;

/**
 * @property Form $form
 */
class CreateViaSearchForm extends Widget implements HasForms
{
    use HasLoadingMessage;
    use InteractsWithForms;
    use InteractsWithSearchProgress;

    protected $listeners = [
        'refreshSearchForm' => '$refresh',
    ];

    protected static string $view = 'filament.resources.product-resource.widgets.create-via-search';

    public ?array $data = [];

    public ?string $searchQuery = null;

    public array $filters = [];

    public array $results = [];

    public ?Product $product = null;

    public static function canView(): bool
    {
        return SearchService::canSearch();
    }

    public function mount(): void
    {
        $this->searchQuery = session()->get($this->searchSessionKey(), $this->product?->title);

        // Populate the form and setup the log.
        $this->form->fill(['keyword' => $this->searchQuery]);
        $this->progressLog[] = \App\Services\Localization\UiMessage::entry('Ready to search');

        // If query exists, save that kicks off the search.
        if (! empty($this->searchQuery)) {
            $this->save(false);
        }
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make('product_search')
                    ->description($this->product
                        ? null
                        : __('Search for a product on the web and create a new product from the search results.')
                    )
                    ->heading($this->product
                        ? null
                        : __('Search via the web'))
                    ->columns(1)
                    ->schema([
                        TextInput::make('keyword')
                            ->label(__('Product name or offer URL'))
                            ->helperText(__('Enter a product name or paste an offer link. Choose which results you want to monitor.'))
                            ->autocomplete()
                            ->required(),

                    ])
                    ->footerActions([
                        Action::make('search_now')
                            ->label(__('Start a search'))
                            ->icon('heroicon-m-magnifying-glass')
                            ->submit('form'),
                    ]),
            ])

            ->statePath('data');
    }

    public function save(bool $force = true)
    {
        if ($this->product) {
            Gate::authorize('view', $this->product);
        }

        $this->form->validate();
        $formSearchQuery = $this->getSearchKeywordFromForm();
        session()->put($this->searchSessionKey(), $formSearchQuery);

        // To prevent issues with livewire not refreshing the page we
        // simply redirect to the page to refresh the component.
        if ($this->searchQuery !== $formSearchQuery && ! empty($formSearchQuery) && ! empty($this->searchQuery)) {
            $this->redirect($this->product?->view_url ?? ProductResource::getUrl('create'), navigate: true);

            return;
        }

        $this->searchQuery = $formSearchQuery;
        $this->showLog = ! empty($this->searchQuery);

        if (! $this->searchQuery) {
            return;
        }

        $service = $this->makeProgressSearchService($this->searchQuery);
        if ($force && ! $service->getInProgress()) {
            $service->restart();
            $this->isComplete = false;
        }

        if ($inProgress = $service->getInProgress()) {
            $this->inProgress = $inProgress;

            Notification::make('searchJobAlreadyInProgress')
                ->title(__('Search job already in progress'))
                ->body(__('Started :ago', ['ago' => Carbon::parse($inProgress)->diffForHumans()]))
                ->warning()
                ->send();
        }

        if ($isComplete = $service->getIsComplete()) {
            $this->isComplete = $isComplete;
        }

        if ($this->isComplete || $this->inProgress) {
            $this->syncProgressFromService();

            return;
        }

        // Avoid empty log.
        $this->progressLog[] = \App\Services\Localization\UiMessage::entry('Preparing to search');

        $this->inProgress = now()->toDateTimeString();
        $this->progressLog[] = \App\Services\Localization\UiMessage::entry('Dispatching search job for ":query"', ['query' => $this->searchQuery]);
        $this->isComplete = false;

        CacheSearchResults::dispatch($this->searchQuery, productId: $this->product?->getKey());

        Notification::make('searchJobDispatched')
            ->title(__('Search job dispatched'))
            ->success()
            ->send();
    }

    protected function resolveProgressSearchQuery(): ?string
    {
        return $this->searchQuery ?: $this->getSearchKeywordFromForm();
    }

    protected function makeProgressSearchService(string $searchQuery): SearchService
    {
        return SearchService::new($searchQuery)->forAdditionalStores($this->product);
    }

    protected function getSearchKeywordFromForm(): string
    {
        return data_get($this->data, 'keyword', '');
    }

    protected function searchSessionKey(): string
    {
        return 'product-search.'.auth()->id().'.'.($this->product?->getKey() ?? 'new');
    }
}
