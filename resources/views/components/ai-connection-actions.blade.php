@props(['method', 'active' => false, 'testLabel' => null])

<div class="flex flex-wrap items-center gap-2">
    @if ($active)
        <x-filament::badge color="success">{{ __('Active for product searches') }}</x-filament::badge>
    @else
        <form action="{{ route('personal-ai.method.save') }}" method="POST">
            @csrf
            <input type="hidden" name="method" value="{{ $method }}">
            <x-filament::button type="submit">{{ __('Use for product searches') }}</x-filament::button>
        </form>
    @endif
    <form action="{{ route('personal-ai.method.test') }}" method="POST">
        @csrf
        <input type="hidden" name="method" value="{{ $method }}">
        <x-filament::button color="gray" type="submit">{{ $testLabel ?? __('Test model') }}</x-filament::button>
    </form>
</div>
