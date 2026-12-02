<?php

namespace App\Filament\Pages\Auth;

use Filament\Forms\Form;
use Filament\Pages\SimplePage;
use Illuminate\Contracts\Support\Htmlable;

abstract class AccountAuthPage extends SimplePage
{
    use \App\Filament\Traits\AccountFeedback;
    protected static string $layout = 'filament.layouts.auth';

    public ?array $data = [];

    abstract protected function fields(): array;

    public function getTitle(): string|Htmlable
    {
        return $this->getHeading();
    }

    public function form(Form $form): Form
    {
        return $form->schema($this->fields())->statePath('data');
    }
}
