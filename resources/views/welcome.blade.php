<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ __('Save product links, follow price history and set price alerts in your personal dashboard.') }}">
    <meta name="theme-color" content="{{ config('cenowiec.theme_color') }}">
    <title>{{ config('app.name') }} - {{ __('Price tracking made simple') }}</title>
    <link rel="icon" href="{{ \App\Support\BrandAssets::url('favicon.ico') }}">
    @include('components.brand-icons')
    @livewireStyles
    @vite(['resources/scss/app.scss', 'resources/js/app.js'])
</head>
<body class="landing-page">
    <livewire:welcome-content />
    @livewireScripts
</body>
</html>
