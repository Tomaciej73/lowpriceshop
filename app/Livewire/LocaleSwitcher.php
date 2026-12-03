<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Component;
use App\Services\Localization\UiLocale;

class LocaleSwitcher extends Component
{
    public function switchTo(string $locale): void
    {
        if (! UiLocale::valid($locale)) {
            return;
        }

        session()->put('ui_locale', $locale);
        if (auth()->check()) {
            \App\Models\User::whereKey(auth()->id())->update(['ui_locale' => $locale]);
            auth()->user()->setAttribute('ui_locale', $locale);
        }
        app()->setLocale($locale);
        $this->dispatch('ui-locale-changed', locale: $locale);
    }

    public function render(): View
    {
        return view('livewire.locale-switcher');
    }
}
