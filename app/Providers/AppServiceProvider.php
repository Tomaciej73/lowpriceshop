<?php

namespace App\Providers;

use App\Enums\NotificationMethods;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\UserResource;
use App\Http\Middleware\RequireAdministrator;
use App\Http\Middleware\RequireActiveAccount;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\Store;
use App\Models\User;
use App\Policies\LogMessagePolicy;
use App\Policies\ProductPolicy;
use App\Policies\ProductSourcePolicy;
use App\Policies\StorePolicy;
use App\Policies\UserPolicy;
use App\Services\CurrencyConverter;
use App\Services\Helpers\NotificationsHelper;
use App\Services\Helpers\QueueHelper;
use App\Services\Helpers\SettingsHelper;
use App\Services\Mail\SmtpTransportFactory;
use App\Services\Oidc\OidcClaims;
use App\Services\Scrapers\Utf8WebScraperHttp;
use ChrisReedIO\Socialment\Models\ConnectedAccount;
use Filament\Actions\StaticAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Infolists\Components\Entry;
use Filament\Navigation\MenuItem;
use Filament\Support\Facades\FilamentView;
use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Event;
use Illuminate\Auth\Events\Login as UserLoggedIn;
use Illuminate\Support\ServiceProvider;
use Jez500\WebScraperForLaravel\WebScraperHttp;
use Livewire\Livewire;
use Yoeriboven\LaravelLogDb\Models\LogMessage;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(\App\Services\Diagnostics\AuditIdentity::class);
        $this->app->singleton(\App\Services\Diagnostics\QueueAudit::class);
        // Convert scraped pages to UTF-8 before they are cached (#203).
        $this->app->bind(WebScraperHttp::class, Utf8WebScraperHttp::class);

        // Scoped so loaded exchange rates are dropped between requests and queued jobs.
        $this->app->scoped(CurrencyConverter::class);
        // Claims from the current OIDC login, shared between provider and role sync.
        $this->app->scoped(OidcClaims::class);
        // Restore Livewire's snapshot locale first, then apply the current user
        // preference before Filament caches form actions, tables and filters.
        Livewire::componentHook(\Livewire\Features\SupportLocales\SupportLocales::class);
        Livewire::componentHook(\App\Livewire\Hooks\LocalizeComponent::class);
        Livewire::componentHook(\App\Livewire\Hooks\AuditComponentFailure::class);
    }

    public function boot(): void
    {
        \App\Support\ApplicationOrigin::apply();
        \Filament\Notifications\Notification::configureUsing(fn ($notification) => $notification->duration((int) config('cenowiec.toast_duration_ms')));
        \App\Services\Diagnostics\DiagnosticEvents::register();
        Mail::extend('smtp', fn (array $config) => app(SmtpTransportFactory::class)->create($config));
        Livewire::addPersistentMiddleware([RequireAdministrator::class, RequireActiveAccount::class]);
        Event::listen(UserLoggedIn::class, function (UserLoggedIn $event): void {
            if ($event->guard === 'web' && app()->bound('session')) {
                session()->put('account.auth_version', (int) $event->user->auth_version);
                $locale = session('ui_locale', $event->user->preferredLocale());
                if (\App\Services\Localization\UiLocale::valid($locale)) {
                    session()->put('ui_locale', $locale);
                    app()->setLocale($locale);
                    if ($event->user->ui_locale !== $locale) {
                        User::whereKey($event->user->id)->update(['ui_locale' => $locale]);
                        $event->user->setAttribute('ui_locale', $locale);
                    }
                }
            }
        });
        $this->registerPolicies();
        $this->doNotStoreOidcTokens();
        $this->registerFilamentSettings();
        $this->setConfigFromAppSettings();
        $this->registerAbout();
        $this->authorizePackages();
    }

    protected function registerPolicies(): void
    {
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(ProductSource::class, ProductSourcePolicy::class);
        Gate::policy(Store::class, StorePolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(LogMessage::class, LogMessagePolicy::class);
    }

    protected function registerFilamentSettings(): void
    {
        // Keep Spotlight separate from Filament's native global-search shortcut.
        config()->set('livewire-ui-spotlight.shortcuts', config('cenowiec.spotlight_shortcuts'));

        // Filament builds a label from the field name when a field has none.
        // Translate those labels too.
        Field::configureUsing(fn (Field $field) => $field->translateLabel());
        \Filament\Forms\Components\RichEditor::configureUsing(fn ($field) => $field
            ->extraInputAttributes(fn ($component): array => ['aria-label' => $component->getLabel()]));
        \Filament\Forms\Components\Select::configureUsing(fn ($field) => $field->extraAlpineAttributes([
            'x-init' => '$nextTick(() => window.localizeSelect($data.select))',
            'x-on:ui-locale-updated.window' => 'window.localizeSelect($data.select)',
        ]));
        Column::configureUsing(fn (Column $column) => $column->translateLabel());
        BaseFilter::configureUsing(fn (BaseFilter $filter) => $filter->translateLabel());
        Entry::configureUsing(fn (Entry $entry) => $entry->translateLabel());
        StaticAction::configureUsing(fn (StaticAction $action) => $action->translateLabel());
        Table::configureUsing(fn (Table $table) => $table
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistColumnSearchesInSession()
            ->persistSortInSession());

        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => Blade::render(
                '@vite([\'resources/scss/app.scss\', \'resources/js/app.js\'])'.
                '@include(\'body.js-settings\')'.
                '@include(\'components.brand-icons\')'.
                '<link rel="manifest" href="/manifest.json">'.
                '<script src="/js/clipboard.js"></script>'
            ),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::SIDEBAR_FOOTER,
            fn (): string => view('components.sidebar-footer', [
                'content' => config('app.version', 'development'),
            ])->render(),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::GLOBAL_SEARCH_AFTER,
            fn (): string => view('components.topbar-add-product', [
                'url' => ProductResource::getUrl('create'),
            ])->render(),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::TOPBAR_END,
            fn (): string => Blade::render('@livewire(\'locale-switcher\')'),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => Blade::render('@livewire(\'ui-appearance\')'),
        );

        Filament::registerUserMenuItems([
            MenuItem::make()
                ->label(fn (): string => __('Account settings'))
                ->url(fn (): ?string => auth()->check()
                    ? UserResource::getUrl('edit', ['record' => auth()->id()])
                    : null)
                ->icon('heroicon-s-cog'),
        ]);
    }

    protected function setConfigFromAppSettings(): void
    {
        // Email.
        $mail = NotificationMethods::Mail->value;
        if (NotificationsHelper::isEnabled($mail)) {
            $encryption = NotificationsHelper::getSetting($mail, 'encryption');
            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp.url' => null,
                'mail.mailers.smtp.scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
                'mail.mailers.smtp.host' => NotificationsHelper::getSetting($mail, 'smtp_host'),
                'mail.mailers.smtp.port' => NotificationsHelper::getSetting($mail, 'smtp_port'),
                'mail.mailers.smtp.username' => NotificationsHelper::getSetting($mail, 'smtp_user'),
                'mail.mailers.smtp.password' => NotificationsHelper::getSetting($mail, 'smtp_password'),
                'mail.mailers.smtp.require_tls' => $encryption === 'tls' || config('mail.mailers.smtp.require_tls'),
                'mail.from.address' => NotificationsHelper::getSetting($mail, 'from_address', config('mail.from.address')),
            ]);
        }

        // Pushover.
        $pushover = NotificationMethods::Pushover->value;
        if (NotificationsHelper::isEnabled($pushover)) {
            config([
                'services.pushover.token' => NotificationsHelper::getSetting($pushover, 'token'),
            ]);
        }

        // Logging.
        config([
            'logging.channels.db.days' => SettingsHelper::getSetting('log_retention_days', 7),
        ]);
    }

    protected function registerAbout(): void
    {
        if (blank(config('app.name'))) {
            return;
        }

        AboutCommand::add(config('app.name'), fn () => [
            __('Version') => config('app.version', 'development'),
            __('Queue Worker') => QueueHelper::isRunning() ? __('Running') : __('Stopped'),
        ]);
    }

    protected function authorizePackages(): void
    {
        Gate::define('viewApiDocs', function (?User $user) {
            return ! is_null($user);
        });
    }

    /**
     * Socialment saves the provider's access and refresh tokens in plain text.
     * Cenowiec never calls the provider after login, so don't keep them.
     */
    protected function doNotStoreOidcTokens(): void
    {
        ConnectedAccount::saving(function (ConnectedAccount $account): void {
            $account->setAttribute('token', '');
            $account->setAttribute('refresh_token', null);
        });
    }
}
