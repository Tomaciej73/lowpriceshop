@props(['id', 'selected' => null, 'models' => []])

@php
    if (filled($selected) && $models !== []) {
        $models[$selected] ??= $selected;
    }
@endphp

<label class="block text-sm font-medium" for="{{ $id }}">{{ __('Model') }}</label>
<x-filament::input.wrapper>
    @if ($models !== [])
        <x-filament::input.select :id="$id" name="model" required>
            <option value="">{{ __('Choose a model') }}</option>
            @foreach ($models as $model => $label)
                <option value="{{ $model }}" @selected((string) $model === $selected)>{{ $label }}</option>
            @endforeach
        </x-filament::input.select>
    @else
        <x-filament::input :id="$id" name="model" :value="$selected" maxlength="120" required />
    @endif
</x-filament::input.wrapper>
