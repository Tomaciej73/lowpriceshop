<?php

namespace App\Filament\Pages;

use App\Enums\Role;
use Filament\Forms\Components\Component;
use Filament\Http\Responses\Auth\Contracts\RegistrationResponse;
use Filament\Pages\Auth\Register as BaseRegister;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use SensitiveParameter;

class Register extends BaseRegister
{
    protected static string $layout = 'filament.layouts.auth';

    public function mount(): void
    {
        abort_unless(config('cenowiec.registration_enabled'), 404);
        parent::mount();
    }

    public function register(): ?RegistrationResponse
    {
        abort_unless(config('cenowiec.registration_enabled'), 404);

        if (is_string(data_get($this->data, 'email'))) {
            $this->data['email'] = Str::lower(trim($this->data['email']));
        }

        $response = parent::register();
        if ($response !== null) {
            session()->forget('url.intended');
        }

        return $response;
    }

    protected function getNameFormComponent(): Component
    {
        return parent::getNameFormComponent()->label(__('Display name'))->rules(['string']);
    }

    protected function handleRegistration(#[SensitiveParameter] array $data): Model
    {
        return $this->getUserModel()::create([
            ...Arr::only($data, ['name', 'email', 'password']),
            'role' => Role::User,
        ]);
    }
}
