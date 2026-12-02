<div class="locale-switcher" role="group" aria-label="{{ __('Language') }}">
    <button type="button" wire:click="switchTo('pl')" wire:loading.attr="disabled"
        @class(['locale-switcher__option', 'is-active' => app()->getLocale() === 'pl'])
        aria-pressed="{{ app()->getLocale() === 'pl' ? 'true' : 'false' }}">PL</button>
    <button type="button" wire:click="switchTo('en')" wire:loading.attr="disabled"
        @class(['locale-switcher__option', 'is-active' => app()->getLocale() === 'en'])
        aria-pressed="{{ app()->getLocale() === 'en' ? 'true' : 'false' }}">EN</button>
</div>
