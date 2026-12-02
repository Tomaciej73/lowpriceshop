@php
    $registrationEnabled = (bool) config('cenowiec.registration_enabled');
    $loginUrl = route('filament.admin.auth.login');
    $registerUrl = $registrationEnabled ? route('filament.admin.auth.register') : null;
    $dashboardUrl = route('filament.admin.pages.home-dashboard');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ __('Save product links, follow price history and set price alerts in your personal dashboard.') }}">
    <meta name="theme-color" content="{{ config('cenowiec.theme_color') }}">
    <title>{{ config('app.name') }} — {{ __('Price tracking made simple') }}</title>
    <link rel="icon" href="{{ \App\Support\BrandAssets::url('favicon.ico') }}">
    @include('components.brand-icons')
    @livewireStyles
    @vite(['resources/scss/app.scss', 'resources/js/app.js'])
</head>
<body class="landing-page">
    <a class="landing-skip" href="#main">{{ __('Skip to content') }}</a>
    <header class="landing-header landing-container">
        <a class="landing-brand" href="{{ route('home') }}" aria-label="{{ __('Home page') }}">
            @include('filament.logo')
        </a>
        <nav class="landing-nav" aria-label="{{ __('Main navigation') }}">
            <livewire:locale-switcher />
            @auth
                <a class="landing-button landing-button--small" href="{{ $dashboardUrl }}">{{ __('My dashboard') }} <span aria-hidden="true">↗</span></a>
            @else
                <a class="landing-login" href="{{ $loginUrl }}">{{ __('Sign in') }}</a>
                @if ($registrationEnabled)
                    <a class="landing-button landing-button--small landing-header-register" href="{{ $registerUrl }}">{{ __('Create an account') }}</a>
                @endif
            @endauth
        </nav>
    </header>

    <main id="main">
        <section class="landing-hero landing-container" aria-labelledby="hero-title">
            <div class="landing-hero-copy">
                <p class="landing-eyebrow"><span aria-hidden="true"></span>{{ __('Your next purchase, on your terms') }}</p>
                <h1 id="hero-title">{{ __('Keep an eye on prices.') }} <span>{{ __('Buy at the right moment.') }}</span></h1>
                <p class="landing-intro">{{ __('Save product links, compare price history and set your target. Your dashboard keeps everything in one place.') }}</p>
                <div class="landing-actions">
                    @auth
                        <a class="landing-button" href="{{ $dashboardUrl }}">{{ __('Open my dashboard') }} <span aria-hidden="true">→</span></a>
                    @else
                        @if ($registrationEnabled)
                            <a class="landing-button" href="{{ $registerUrl }}">{{ __('Create an account') }} <span aria-hidden="true">→</span></a>
                        @else
                            <a class="landing-button" href="{{ $loginUrl }}">{{ __('Sign in') }} <span aria-hidden="true">→</span></a>
                        @endif
                        <a class="landing-text-link" href="#how-it-works">{{ __('See how it works') }} <span aria-hidden="true">↓</span></a>
                    @endauth
                </div>
                <p class="landing-private"><x-heroicon-o-lock-closed aria-hidden="true" />{{ __('A personal account. A private product list.') }}</p>
                @if (! $registrationEnabled && ! auth()->check())
                    <p class="landing-closed">{{ __('Registration is currently closed. Existing users can still sign in.') }}</p>
                @endif
            </div>
            <figure class="landing-visual">
                @if (filled(config('cenowiec.login_background')))
                    <img src="{{ \App\Support\BrandAssets::url(config('cenowiec.login_background')) }}" alt="" aria-hidden="true" width="1600" height="1200" fetchpriority="high">
                @endif
                <figcaption><x-heroicon-o-chart-bar aria-hidden="true" />{{ __('Less checking. More perspective.') }}</figcaption>
            </figure>
        </section>

        <section class="landing-features landing-container" aria-labelledby="features-title">
            <div class="landing-section-heading">
                <p class="landing-eyebrow">{{ __('One place for your watchlist') }}</p>
                <h2 id="features-title">{{ __('Turn price changes into useful information.') }}</h2>
            </div>
            <div class="landing-feature-grid">
                <article>
                    <span class="landing-feature-icon"><x-heroicon-o-bookmark aria-hidden="true" /></span>
                    <h3>{{ __('Your products, together') }}</h3>
                    <p>{{ __('Keep the products you want to buy in one list and compare offers for the same product.') }}</p>
                </article>
                <article>
                    <span class="landing-feature-icon landing-feature-icon--green"><x-heroicon-o-chart-bar aria-hidden="true" /></span>
                    <h3>{{ __('History behind the price') }}</h3>
                    <p>{{ __('See how a price has changed over time before deciding whether an offer is attractive.') }}</p>
                </article>
                <article>
                    <span class="landing-feature-icon landing-feature-icon--violet"><x-heroicon-o-bell-alert aria-hidden="true" /></span>
                    <h3>{{ __('A target that matters to you') }}</h3>
                    <p>{{ __('Set a target price and choose how to receive price and availability notifications.') }}</p>
                </article>
            </div>
        </section>

        <section class="landing-how" id="how-it-works" aria-labelledby="steps-title">
            <div class="landing-container">
                <div class="landing-section-heading">
                    <p class="landing-eyebrow">{{ __('From a link to a watchlist') }}</p>
                    <h2 id="steps-title">{{ __('Start with the product you care about.') }}</h2>
                </div>
                <ol class="landing-steps">
                    <li><span class="landing-step-number" aria-hidden="true">01</span><div><h3>{{ __('Create your account') }}</h3><p>{{ __('Sign up with your display name, email and password. Your product list starts empty and belongs to you.') }}</p></div></li>
                    <li><span class="landing-step-number" aria-hidden="true">02</span><div><h3>{{ __('Add a product link') }}</h3><p>{{ __('Paste a product URL. The application tries to detect the store and read the product details automatically.') }}</p></div></li>
                    <li><span class="landing-step-number" aria-hidden="true">03</span><div><h3>{{ __('Follow the changes') }}</h3><p>{{ __('Set your target, review the history and keep track of your offers from your dashboard.') }}</p></div></li>
                </ol>
            </div>
        </section>

        <section class="landing-bottom landing-container" aria-labelledby="start-title">
            <div><h2 id="start-title">{{ __('Make room for a better purchase.') }}</h2><p>{{ __('Your next shopping decision starts with a little more information.') }}</p></div>
            @auth
                <a class="landing-button" href="{{ $dashboardUrl }}">{{ __('My dashboard') }} <span aria-hidden="true">→</span></a>
            @else
                <a class="landing-button" href="{{ $registerUrl ?? $loginUrl }}">{{ $registrationEnabled ? __('Create an account') : __('Sign in') }} <span aria-hidden="true">→</span></a>
            @endauth
        </section>
    </main>
    <footer class="landing-footer landing-container"><span>{{ config('app.name') }}</span><span>{{ __('Price history. Personal watchlists. Informed decisions.') }}</span></footer>
    @livewireScripts
</body>
</html>
