<div class="py-2 px-4 text-xs text-gray-600 dark:text-gray-400">
    @if (auth()->user()?->isAdmin())
        <a href="{{ \App\Filament\Pages\StatusPage::getUrl() }}" title="{{ __('Application status') }}">{{ $content }}</a>
    @else
        <span>{{ $content }}</span>
    @endif
</div>
