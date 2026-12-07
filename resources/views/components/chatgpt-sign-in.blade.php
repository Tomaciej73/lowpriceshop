@props(['color' => 'primary'])

<form action="{{ route('personal-ai.plan.connect', absolute: false) }}" method="POST">
    @csrf
    <x-filament::button :color="$color" type="submit" data-oai-siwc-button>{{ __('Continue with ChatGPT') }}</x-filament::button>
</form>
