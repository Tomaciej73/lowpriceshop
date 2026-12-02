<?php

namespace App\Filament\Resources\LogMessageResource\Pages;

use App\Filament\Pages\ListRecords;
use App\Filament\Resources\LogMessageResource;

class ListLogMessages extends ListRecords
{
    protected static string $resource = LogMessageResource::class;

    protected function getHeaderActions(): array
    {
        return [\Filament\Actions\Action::make('downloadDiagnostics')->label(__('Download diagnostic report'))->icon('heroicon-o-arrow-down-tray')
            ->action(function () {
                abort_unless(auth()->user()?->isAdmin(), 403);
                $report = app(\App\Services\Diagnostics\MailDiagnostics::class)->export();
                \Illuminate\Support\Facades\Log::info('Pobrano zanonimizowany raport diagnostyczny.', ['event' => 'diagnostics.download', 'actor_id' => auth()->id()]);
                return response()->streamDownload(fn () => print($report), 'diagnostyka-'.now()->format('Y-m-d-His').'.txt', ['Content-Type' => 'text/plain; charset=UTF-8']);
            })];
    }
}
