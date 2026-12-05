<?php

namespace App\Providers\Filament;

use App\Filament\Pages\CurrencyPreferencesPage;
use App\Filament\Pages\HomeDashboard;
use App\Filament\Pages\Login;
use App\Filament\Pages\Register;
use App\Filament\Pages\StatusPage;
use App\Filament\Pages\SearchPreferencesPage;
use App\Filament\Pages\Auth\VerifyEmail;
use App\Filament\Pages\Auth\ForgotPassword;
use App\Filament\Pages\Auth\ResetPassword;
use App\Filament\Plugins\ApiKeyPlugin;
use App\Filament\Resources\ApiKeyResource;
use App\Filament\Resources\NotificationHistoryResource;
use App\Http\Middleware\ApplyUiLocale;
use App\Http\Middleware\PrivatePanelResponse;
use App\Http\Middleware\RequireActiveAccount;
use App\Services\Oidc\OidcRoleSync;
use App\Services\Oidc\OidcUserResolver;
use App\Support\BrandAssets;
use ChrisReedIO\Socialment\Models\ConnectedAccount;
use ChrisReedIO\Socialment\SocialmentPlugin;
use Filament\Contracts\Plugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Illuminate\Support\Facades\Route;
use pxlrbt\FilamentSpotlight\SpotlightPlugin;

class AdminPanelProvider extends PanelProvider
{
    public const array PRIMARY_COLOR = Color::Blue;

    public const array DEFAULT_PAGINATION = [25, 50, 100, 'all'];

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path(trim((string) config('cenowiec.panel_path'), '/'))
            ->font('Inter', url: 'https://fonts.bunny.net/css?family=inter:400,500,600,700,800&display=swap')
            ->brandLogo(fn () => view('filament.logo'))
            ->brandLogoHeight('2.5rem')
            ->favicon(BrandAssets::url('favicon.ico'))
            ->login(Login::class)
            ->registration(config('cenowiec.registration_enabled') ? Register::class : null)
            ->routes(function (): void {
                Route::get('/verify-email', VerifyEmail::class)->name('auth.verify-email');
                Route::get('/forgot-password', ForgotPassword::class)->name('auth.forgot-password');
                Route::get('/reset-password', ResetPassword::class)->name('auth.reset-password');
            })
            // Warn before leaving a form with unsaved changes.
            ->unsavedChangesAlerts()
            ->maxContentWidth(MaxWidth::Full)
            // Scale the sidebar with the screen, so it does not take a quarter of a laptop screen.
            ->sidebarWidth('clamp(14rem, 16vw, 17rem)')
            // Blue marks actions, green means a good price. Rose is a bad price, violet is a user alert,
            // amber is system health.
            ->colors([
                'primary' => self::PRIMARY_COLOR,
                'gray' => Color::Zinc,
                'success' => Color::Emerald,
                'danger' => Color::Rose,
                'warning' => Color::Amber,
                'info' => Color::Violet,
            ])
            ->navigationItems(filled(config('cenowiec.help_url')) ? [
                NavigationItem::make(__('Help'))
                    ->group(__('System'))
                    ->sort(1000)
                    ->url(config('cenowiec.help_url'), shouldOpenInNewTab: true)
                    ->icon('heroicon-o-question-mark-circle'),
            ] : [])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                HomeDashboard::class,
                StatusPage::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                // These get auto discovered, if not add manually.
            ])
            ->plugins([
                ApiKeyPlugin::make(),
                SpotlightPlugin::make(),
                ...$this->oidcPlugins(),
            ])
            ->userMenuItems([
                MenuItem::make()
                    ->label(fn (): string => __('Search preferences'))
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->url(fn (): string => SearchPreferencesPage::getUrl()),
                MenuItem::make()
                    ->label(fn (): string => __('My currencies'))
                    ->icon('heroicon-o-currency-dollar')
                    ->url(fn (): string => CurrencyPreferencesPage::getUrl()),
                MenuItem::make()
                    ->label(fn (): string => __('Notifications'))
                    ->icon('heroicon-o-bell')
                    ->url(fn (): string => NotificationHistoryResource::getUrl('index')),
                MenuItem::make()
                    ->label(fn (): string => __('API keys'))
                    ->icon('heroicon-o-key')
                    ->url(fn (): string => ApiKeyResource::getUrl('index')),
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->middleware([ApplyUiLocale::class], isPersistent: true)
            ->middleware([PrivatePanelResponse::class], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
                RequireActiveAccount::class,
            ])
            // Cmd/Ctrl + K focuses the topbar search, and the field shows the key.
            ->globalSearchKeyBindings(['mod+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->breadcrumbs(false)
            ->databaseNotifications();
    }

    /**
     * Single sign-on via OIDC, only registered when OIDC_ENABLED=true.
     *
     * @see config/oidc.php
     *
     * @return list<Plugin>
     */
    protected function oidcPlugins(): array
    {
        if (! config('oidc.enabled')) {
            return [];
        }

        return [
            SocialmentPlugin::make()
                ->registerProvider('oidc', 'heroicon-o-key', config()->string('oidc.label'))
                ->createUserUsing(fn (ConnectedAccount $account) => resolve(OidcUserResolver::class)($account))
                ->preLogin(fn (ConnectedAccount $account) => resolve(OidcRoleSync::class)($account)),
        ];
    }
}
