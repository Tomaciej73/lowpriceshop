<div hidden aria-hidden="true"
    x-data="{}"
    x-init="$wire.setTheme(localStorage.getItem('theme') || @js(filament()->getDefaultThemeMode()->value))"
    x-on:theme-changed.window="$wire.setTheme($event.detail)">
</div>
