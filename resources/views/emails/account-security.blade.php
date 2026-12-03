<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="{{ $mailTheme === 'system' ? 'light dark' : $mailTheme.' only' }}"><meta name="supported-color-schemes" content="{{ $mailTheme === 'system' ? 'light dark' : $mailTheme }}">
    <title>{{ $messageTitle }} — {{ config('app.name') }}</title>
    <style>@media only screen and (max-width:600px){.mail-shell{width:100%!important}.mail-content{padding:28px 22px!important}.mail-title{font-size:25px!important}.mail-code{font-size:30px!important;letter-spacing:7px!important}.mail-outer{padding:20px 12px!important}}</style>
    @if ($mailTheme === 'system')
        <style>@media (prefers-color-scheme: dark) { @include('emails.partials.dark-styles') }</style>
    @endif
</head>
<body class="mail-background" data-mail-theme="{{ $mailTheme }}" style="margin:0;padding:0;background-color:{{ $palette['background'] }};color:{{ $palette['text'] }};font-family:Arial,Helvetica,sans-serif;-webkit-text-size-adjust:100%">
<div style="display:none;max-height:0;overflow:hidden;opacity:0">{{ $messageTitle }}. {{ __('Account security') }} — {{ config('app.name') }}.</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="mail-background" style="background-color:{{ $palette['background'] }}"><tr><td class="mail-outer" align="center" style="padding:40px 20px">
    <table role="presentation" width="560" cellpadding="0" cellspacing="0" class="mail-shell" style="width:100%;max-width:560px;border-collapse:separate">
        <tr><td style="padding:0 0 24px">
            <table role="presentation" cellpadding="0" cellspacing="0"><tr>
                <td width="40" style="padding-right:10px">@isset($message)<img src="{{ $message->embed(public_path('images/icon.png')) }}" width="34" height="34" alt="" style="display:block;border:0;border-radius:10px">@endisset</td>
                <td class="mail-heading" style="font-size:22px;font-weight:bold;color:{{ $palette['heading'] }}">{{ config('app.name') }}</td>
            </tr></table>
        </td></tr>
        <tr><td style="height:5px;background:#3b82f6;border-radius:16px 16px 0 0"></td></tr>
        <tr><td class="mail-content mail-surface" style="padding:36px;background-color:{{ $palette['surface'] }};border:1px solid {{ $palette['border'] }};border-top:0;border-radius:0 0 16px 16px">
            <p class="mail-link" style="margin:0 0 16px;color:{{ $palette['accent'] }};font-size:12px;font-weight:bold;letter-spacing:1px;text-transform:uppercase">{{ __('Account security') }}</p>
            <h1 class="mail-title mail-heading" style="font-size:28px;line-height:1.25;color:{{ $palette['heading'] }};margin:0 0 22px;font-weight:bold">{{ $messageTitle }}</h1>
            @if (isset($details['code']))
                @if (($details['verification_reason'] ?? null) === 'email_change')
                    <p class="mail-text" style="font-size:15px;line-height:1.75;color:{{ $palette['text'] }};margin:0 0 24px">{{ __('Enter the code on the email confirmation screen in account settings, or open the link below. Until confirmation, sign in with your current email address. Changing only your email address does not change your password.') }}</p>
                @else
                <p class="mail-text" style="font-size:15px;line-height:1.75;color:{{ $palette['text'] }};margin:0 0 24px">{{ __('Enter this one-time code in the application or open the link below.') }}</p>
                @endif
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" class="mail-code-panel" style="padding:24px 12px;background-color:{{ $palette['code_background'] }};border:1px solid {{ $palette['code_border'] }};border-radius:12px">
                    <p class="mail-code-label" style="margin:0 0 10px;color:{{ $palette['accent'] }};font-size:12px">{{ __('One-time code') }}</p>
                    <p class="mail-code" style="margin:0;color:{{ $palette['code'] }};font-family:Consolas,monospace;font-size:38px;font-weight:bold;letter-spacing:10px">{{ $details['code'] }}</p>
                </td></tr></table>
                <p class="mail-muted" style="font-size:13px;color:{{ $palette['muted'] }};line-height:1.6;margin:18px 0 26px">{{ __('This code and link expire in :minutes minutes.', ['minutes' => $details['minutes']]) }}</p>
                <table role="presentation" cellpadding="0" cellspacing="0"><tr><td bgcolor="{{ $palette['button'] }}" class="mail-button" style="background-color:{{ $palette['button'] }};border-radius:9px;mso-padding-alt:15px 24px">
                    <a href="{{ $details['url'] }}" style="display:inline-block;padding:15px 24px;color:#ffffff;font-size:14px;font-weight:bold;text-decoration:none;border-radius:9px">{{ $details['type'] === 'verify_email' ? __('Confirm email address') : __('Set a new password') }}</a>
                </td></tr></table>
                <p class="mail-muted mail-border" style="margin:28px 0 0;padding-top:22px;border-top:1px solid {{ $palette['border'] }};font-size:12px;line-height:1.8;color:{{ $palette['muted'] }}">{{ __('If you did not request this message, ignore it. Do not share the code or link with anyone.') }}</p>
                <p class="mail-muted" style="margin:18px 0 6px;font-size:12px;line-height:1.6;color:{{ $palette['muted'] }}">{{ __('If the button does not work, copy this link into your browser:') }}</p>
                <p style="margin:0;word-break:break-all;overflow-wrap:anywhere;font-size:11px;line-height:1.6"><a href="{{ $details['url'] }}" class="mail-link" style="color:{{ $palette['accent'] }};word-break:break-all">{{ $details['url'] }}</a></p>
            @else
                <p class="mail-text" style="font-size:15px;line-height:1.75;color:{{ $palette['text'] }};margin:0 0 22px">{{ $details['type'] === 'email_change_requested' ? __('A change of your email address was requested. Your current address remains active until the new address is confirmed. If this was not you, contact the administrator and secure your account.') : __('The security settings of your account have changed. If this was not you, contact the administrator and secure your account.') }}</p>
            @endif
            @if (isset($details['context']))
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="mail-border" style="margin-top:24px;border-top:1px solid {{ $palette['border'] }}"><tr><td class="mail-muted" style="padding-top:20px;font-size:12px;line-height:1.9;color:{{ $palette['muted'] }};word-break:break-word">
                    {{ __('Time') }}: {{ $details['context']['time'] }}<br>{{ __('IP address') }}: {{ $details['context']['ip'] }}<br>{{ __('Browser') }}: {{ $details['context']['browser'] }}
                </td></tr></table>
            @endif
        </td></tr>
        <tr><td align="center" class="mail-muted" style="padding:24px 12px;font-size:11px;line-height:1.8;color:{{ $palette['muted'] }}">© {{ now()->year }} {{ config('app.name') }}<br>{{ __('This is an automated account security message.') }}</td></tr>
    </table>
</td></tr></table>
</body>
</html>
