<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Component;

class WelcomeContent extends Component
{
    public function render(): View
    {
        return view('livewire.welcome-content');
    }
}
