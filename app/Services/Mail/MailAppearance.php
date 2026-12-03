<?php

namespace App\Services\Mail;

use App\Models\User;

class MailAppearance
{
    public static function normalize(mixed $theme): string
    {
        return in_array($theme, ['light', 'dark', 'system'], true) ? $theme : 'system';
    }

    public static function forUser(User $user): string
    {
        return self::normalize($user->ui_theme);
    }

    /** Colors are inlined so the message remains readable without media-query support. */
    public static function palette(string $theme): array
    {
        return $theme === 'dark'
            ? ['background' => '#0b1120', 'surface' => '#18181b', 'border' => '#303036', 'heading' => '#fafafa', 'text' => '#b8bac5', 'muted' => '#a1a1aa', 'accent' => '#93c5fd', 'code_background' => '#102041', 'code_border' => '#284779', 'code' => '#ffffff', 'button' => '#2563eb']
            : ['background' => '#f3f6fb', 'surface' => '#ffffff', 'border' => '#dce4ef', 'heading' => '#111827', 'text' => '#334155', 'muted' => '#526177', 'accent' => '#1d4ed8', 'code_background' => '#eff6ff', 'code_border' => '#bfdbfe', 'code' => '#102041', 'button' => '#2563eb'];
    }
}
