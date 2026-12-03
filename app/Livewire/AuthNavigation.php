<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Component;

class AuthNavigation extends Component
{
    public function render(): View
    {
        return view('livewire.auth-navigation');
    }
}
