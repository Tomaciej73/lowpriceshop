<?php

namespace App\Livewire\Hooks;

use App\Services\Localization\UiMessage;
use App\Services\Localization\UiLocale;
use Illuminate\Validation\ValidationException;
use Livewire\ComponentHook;
use Throwable;

class LocalizeComponent extends ComponentHook
{
    private bool $languageChanged = false;

    public function hydrate(array $memo): void
    {
        // Livewire restores the locale saved in each component's snapshot. The
        // shared session preference must win when another component switches it.
        UiLocale::applyPreference();
        $this->languageChanged = ($memo['ui_locale'] ?? $memo['locale'] ?? app()->getLocale()) !== app()->getLocale();
    }

    public function render(): void
    {
        // Lazy widgets can hydrate an inner mount-parameter snapshot after the
        // outer hydrate hook. Its saved locale must not leak into this render.
        UiLocale::applyPreference();
        if ($this->languageChanged && $this->component instanceof \Filament\Notifications\Livewire\Notifications) {
            foreach ($this->component->notifications as $notification) {
                $notification->title(UiMessage::render((string) $notification->getTitle()));
                $notification->body(UiMessage::render((string) $notification->getBody()));
                foreach ($notification->getActions() as $action) {
                    if ($action instanceof \Filament\Notifications\Actions\Action) {
                        $action->label(UiMessage::render((string) $action->getLabel()));
                    }
                }
            }
        }
        if (! $this->languageChanged || $this->component->getErrorBag()->isEmpty()) {
            return;
        }
        // Keep the MessageBag instance shared with Blade by Livewire's validation hook.
        $bag = $this->component->getErrorBag();
        $localized = [];
        foreach ($bag->getMessages() as $field => $messages) {
            try {
                $this->component->validateOnly($field);
            } catch (ValidationException $e) {
                $localized[$field] = $e->errors()[$field] ?? array_map(UiMessage::render(...), $messages);
            } catch (Throwable) {
                $localized[$field] = array_map(UiMessage::render(...), $messages);
            }
        }
        foreach ($bag->keys() as $field) {
            $bag->forget($field);
        }
        $bag->merge($localized);
        $this->component->setErrorBag($bag);
    }

    public function dehydrate($context): void
    {
        $context->addMemo('ui_locale', app()->getLocale());
    }
}
