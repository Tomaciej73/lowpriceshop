<?php

namespace App\Filament\Resources\ProductResource\Widgets;

use App\Filament\Concerns\InteractsWithSearchProgress;
use App\Filament\Resources\ProductResource;
use App\Filament\Traits\HasLoadingMessage;
use App\Jobs\CacheSearchResults;
use App\Models\Product;
use App\Services\Ai\ChatGptPlan;
use App\Services\Localization\UiMessage;
use App\Services\SearchService;
use Carbon\Carbon;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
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

    public string $savedSearchId = '';

    public static function canView(): bool
    {
        return SearchService::canSearch();
    }

    public function mount(): void
    {
        if ($this->product) {
            Gate::authorize('view', $this->product);
        }
        $this->searchQuery = session()->get($this->searchSessionKey(), $this->product?->title);

        // Populate the form and setup the log.
        $this->form->fill(['keyword' => $this->searchQuery]);
        $this->progressLog[] = UiMessage::entry('Ready to search');

        if ($this->product) {
            $this->syncProgressFromService();
            $this->showLog = $this->inProgress !== false;
        } elseif (! empty($this->searchQuery)) {
            $this->save(false);
        }
    }

    public function savedSearches(): Collection
    {
        if (! $this->product) {
            return collect();
        }

        Gate::authorize('view', $this->product);

        return $this->product->offerSearches()->where('user_id', auth()->id())->latest('id')
            ->limit(max(1, (int) config('search_offers.saved_searches_per_product')))->get();
    }

    public function showCurrentResults(): bool
    {
        if (! $this->isComplete || ! $this->searchQuery || $this->savedSearchId !== '') {
            return false;
        }

        return ! $this->product || strtotime($this->isComplete) > now()->subSeconds(max(1, (int) config('search_offers.verification_ttl_seconds')))->timestamp;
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
                        Toggle::make('use_chatgpt_plan')
                            ->label(__('Use ChatGPT for this search'))
                            ->helperText(__('Send the product name and offer titles to ChatGPT to review matches and find more stores.'))
                            ->visible(fn (): bool => app(ChatGptPlan::class)->searchConnectionId(auth()->user()) !== null)
                            ->default(false),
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
            abort_unless(self::canView(), 403);
        }

        $this->form->validate();
        $formSearchQuery = $this->getSearchKeywordFromForm();
        $planConnection = $force && ($this->data['use_chatgpt_plan'] ?? false)
            ? app(ChatGptPlan::class)->searchConnectionId(auth()->user())
            : null;
        session()->put($this->searchSessionKey(), $formSearchQuery);

        // To prevent issues with livewire not refreshing the page we
        // simply redirect to the page to refresh the component.
        if ($planConnection === null && ! $this->product && $this->searchQuery !== $formSearchQuery
            && ! empty($formSearchQuery) && ! empty($this->searchQuery)) {
            $this->redirect(ProductResource::getUrl('create'), navigate: true);

            return;
        }

        if (($this->product || $planConnection !== null) && $this->searchQuery !== $formSearchQuery) {
            $this->inProgress = false;
            $this->isComplete = false;
            $this->progressLog = [];
        }
        $this->savedSearchId = '';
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
        $this->progressLog[] = UiMessage::entry('Preparing to search');

        $this->inProgress = now()->toDateTimeString();
        $this->progressLog[] = UiMessage::entry('Dispatching search job for ":query"', ['query' => $this->searchQuery]);
        $this->isComplete = false;

        CacheSearchResults::dispatch($this->searchQuery, productId: $this->product?->getKey(), chatGptPlanConnection: $planConnection);
        $this->data['use_chatgpt_plan'] = false;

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
