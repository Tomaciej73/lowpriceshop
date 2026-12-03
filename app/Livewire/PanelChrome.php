<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class PanelChrome extends Component
{
    #[Locked]
    public string $area;

    #[Locked]
    public array $activeItems = [];

    public function mount(string $area): void
    {
        abort_unless(in_array($area, ['topbar', 'sidebar'], true) && auth()->check(), 403);
        $this->area = $area;
        foreach (filament()->getNavigation() as $group) {
            $this->rememberActiveItems($group->getItems());
        }
    }

    private function rememberActiveItems(iterable $items): void
    {
        foreach ($items as $item) {
            $this->activeItems[(string) $item->getUrl()] = $item->isActive();
            $this->rememberActiveItems($item->getChildItems());
        }
    }

    private function restoreActiveItems(iterable $items): void
    {
        foreach ($items as $item) {
            $item->isActiveWhen(fn (): bool => $this->activeItems[(string) $item->getUrl()] ?? false);
            $this->restoreActiveItems($item->getChildItems());
        }
    }

    public function render(): View
    {
        abort_unless(auth()->check(), 403);
        $navigation = filament()->getNavigation();
        foreach ($navigation as $group) {
            $this->restoreActiveItems($group->getItems());
        }

        return view('livewire.panel-'.$this->area, compact('navigation'));
    }
}
