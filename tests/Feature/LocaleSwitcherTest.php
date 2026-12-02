<?php

namespace Tests\Feature;

use App\Livewire\LocaleSwitcher;
use Livewire\Livewire;
use Tests\TestCase;

class LocaleSwitcherTest extends TestCase
{
    public function test_switches_language_without_clearing_session(): void
    {
        session()->put('shopping_context', 'preserved');

        Livewire::test(LocaleSwitcher::class)
            ->call('switchTo', 'pl')
            ->assertDispatched('ui-locale-changed');

        $this->assertSame('pl', session('ui_locale'));
        $this->assertSame('preserved', session('shopping_context'));
        $this->assertSame('Język', __('Language'));

        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'en');

        $this->assertSame('en', session('ui_locale'));
        $this->assertSame('Language', __('Language'));
    }

    public function test_rejects_unsupported_language(): void
    {
        Livewire::test(LocaleSwitcher::class)->call('switchTo', 'de');

        $this->assertNull(session('ui_locale'));
    }
}
