{{ config('app.name') }} — {{ $messageTitle }}

@if (isset($details['code']))
{{ __('Enter this one-time code in the application or open the link below.') }}

{{ $details['code'] }}

{{ __('This code and link expire in :minutes minutes.', ['minutes' => $details['minutes']]) }}

{{ $details['url'] }}

{{ __('If you did not request this message, ignore it. Do not share the code or link with anyone.') }}
@else
{{ $details['type'] === 'email_change_requested' ? __('A change of your email address was requested. Your current address remains active until the new address is confirmed. If this was not you, contact the administrator and secure your account.') : __('The security settings of your account have changed. If this was not you, contact the administrator and secure your account.') }}
@endif

@if (isset($details['context']))
{{ __('Time') }}: {{ $details['context']['time'] }}
{{ __('IP address') }}: {{ $details['context']['ip'] }}
{{ __('Browser') }}: {{ $details['context']['browser'] }}
@endif
