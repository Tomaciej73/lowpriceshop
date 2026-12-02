<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Component;

class LocaleSwitcher extends Component
{
    public function switchTo(string $locale): void
    {
        if (! in_array($locale, ['pl', 'en'], true)) {
            return;
        }

        session()->put('ui_locale', $locale);
        app()->setLocale($locale);
        $this->dispatch('ui-locale-changed');
    }

    public function render(): View
    {
        return view('livewire.locale-switcher');
    }
}
