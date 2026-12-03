<?php

namespace App\Filament\Resources\LogMessageResource\Pages;

use App\Filament\Resources\LogMessageResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use App\Services\Diagnostics\AuditPresentation;
use Livewire\Attributes\Computed;

class ViewLogMessage extends ViewRecord
{
    protected static string $resource = LogMessageResource::class;

    protected static string $view = 'filament.pages.log_message.view';

    public function getTitle(): string|Htmlable
    {
        // @pun-ignore-next-line analyse/undefined/assigned-property -- This is a dynamic property defined in external package.
        return $this->record->message;
    }

    public function detailsJson(): string
    {
        $record = $this->getRecord();
        return json_encode([
            'id' => $record->getKey(),
            'logged_at' => $record->logged_at,
            'level' => $record->level_name,
            'message' => $record->message,
            'context' => [...($record->context ?? []), 'audit' => $this->audit],
            'extra' => $record->extra ?? [],
        ], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    }

    #[Computed]
    public function audit(): array
    {
        return app(AuditPresentation::class)->details($this->getRecord());
    }

    public function identityLabel(array $person): string
    {
        return app(AuditPresentation::class)->identityLabel($person);
    }

    public function resultLabel(): string
    {
        return app(AuditPresentation::class)->statusLabel(data_get($this->audit, 'result.status'));
    }

    public function usesCurrentProfile(): bool
    {
        return app(AuditPresentation::class)->usesCurrentProfile($this->audit);
    }

    public function detailsDescription(): string
    {
        $context = $this->getRecord()->context ?? [];
        if (isset($context['audit'])) {
            return __('The audit contains the actor, intended action, outcome and recorded changes. Passwords, codes and tokens are hidden.');
        }
        if (str_starts_with($context['event'] ?? '', 'model.')) {
            return __('This older entry contains only the data recorded at the time. Values before and after the operation are available for new audit entries.');
        }
        return __('All recorded event details in JSON format.');
    }
}
