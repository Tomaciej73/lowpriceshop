<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use App\Services\Mail\MailAppearance;

class AccountSecurityMail extends Mailable
{
    public function __construct(public array $content)
    {
        $this->locale($content['locale']);
        $this->to($content['email']);
    }

    public function build(): self
    {
        $title = match ($this->content['type']) {
            'verify_email' => ($this->content['verification_reason'] ?? null) === 'email_change' ? __('Confirm your new email address') : __('Activation code'),
            'reset_password' => __('Reset your password'),
            'password_changed' => __('Your password has been changed'),
            'email_changed' => __('Your email address has been changed'),
            'email_change_requested' => __('Email address change requested'),
        };

        $theme = MailAppearance::normalize($this->content['theme'] ?? null);

        return $this->subject($title.' - '.config('app.name'))
            ->view('emails.account-security')
            ->text('emails.account-security-text')
            ->with(['messageTitle' => $title, 'details' => $this->content, 'mailTheme' => $theme, 'palette' => MailAppearance::palette($theme)]);
    }
}
