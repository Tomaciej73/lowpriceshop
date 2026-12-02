<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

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
            'verify_email' => __('Activation code'),
            'reset_password' => __('Reset your password'),
            'password_changed' => __('Your password has been changed'),
            'email_changed' => __('Your email address has been changed'),
        };

        return $this->subject($title.' — '.config('app.name'))
            ->view('emails.account-security')
            ->text('emails.account-security-text')
            ->with(['messageTitle' => $title, 'details' => $this->content]);
    }
}
