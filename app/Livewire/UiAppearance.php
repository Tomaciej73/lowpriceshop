<?php

namespace App\Livewire;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Renderless;
use Livewire\Component;

class UiAppearance extends Component
{
    #[Renderless]
    public function setTheme(string $theme): void
    {
        if (! in_array($theme, ['light', 'dark', 'system'], true)) {
            return;
        }

        session()->put('ui_theme', $theme);
        if (auth()->check() && auth()->user()->ui_theme !== $theme) {
            User::whereKey(auth()->id())->update(['ui_theme' => $theme]);
            auth()->user()->setAttribute('ui_theme', $theme);
        }
    }

    public function render(): View
    {
        return view('livewire.ui-appearance');
    }
}
