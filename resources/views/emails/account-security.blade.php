<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $messageTitle }} — {{ config('app.name') }}</title></head>
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,sans-serif;color:#14213b">
<table role="presentation" style="width:100%;max-width:560px;margin:0 auto;border-collapse:collapse"><tr><td style="padding:32px;background:#ffffff;border-radius:16px">
    <p style="margin:0 0 24px;color:#1d4ed8;font-size:20px;font-weight:bold">{{ config('app.name') }}</p>
    <h1 style="font-size:24px;line-height:1.35;margin:0 0 20px">{{ $messageTitle }}</h1>
    @if (isset($details['code']))
        <p>{{ __('Enter this one-time code in the application or open the link below.') }}</p>
        <p style="font-size:32px;font-weight:bold;letter-spacing:8px;text-align:center;padding:20px 10px;background:#eff6ff;border-radius:10px">{{ $details['code'] }}</p>
        <p>{{ __('This code and link expire in :minutes minutes.', ['minutes' => $details['minutes']]) }}</p>
        <p style="padding:16px 0"><a href="{{ $details['url'] }}" style="display:inline-block;padding:14px 22px;background:#1d4ed8;color:#ffffff;border-radius:8px;text-decoration:none">{{ $details['type'] === 'verify_email' ? __('Confirm email address') : __('Set a new password') }}</a></p>
        <p style="font-size:13px;color:#64748b">{{ __('If you did not request this message, ignore it. Do not share the code or link with anyone.') }}</p>
    @else
        <p>{{ __('The security settings of your account have changed. If this was not you, contact the administrator and secure your account.') }}</p>
    @endif
    @if (isset($details['context']))
        <hr style="border:0;border-top:1px solid #e2e8f0;margin:24px 0">
        <p style="font-size:12px;color:#64748b">{{ __('Time') }}: {{ $details['context']['time'] }}<br>{{ __('IP address') }}: {{ $details['context']['ip'] }}<br>{{ __('Browser') }}: {{ $details['context']['browser'] }}</p>
    @endif
</td></tr></table>
</body>
</html>
