<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum AvailabilityAlertScope: string implements HasLabel
{
    case Off = 'off';
    case Selected = 'selected';
    case All = 'all';

    public function getLabel(): string
    {
        return match ($this) {
            self::Off => __('No availability alerts'),
            self::Selected => __('Selected offers only'),
            self::All => __('All monitored offers'),
        };
    }
}
