@include('mail::themes.default')
@php($palette = \App\Services\Mail\MailAppearance::palette($mailTheme ?? 'system'))
body, .wrapper, .body { background-color: {{ $palette['background'] }}; color: {{ $palette['text'] }}; }
.header { padding: 32px 0 24px; }
.header a, h1, h2, h3 { color: {{ $palette['heading'] }}; }
.inner-body { background-color: {{ $palette['surface'] }}; border: 1px solid {{ $palette['border'] }}; border-top: 5px solid #3b82f6; border-radius: 14px; }
.content-cell { padding: 32px; }
a, .product-card a { color: {{ $palette['accent'] }}; }
.footer, .footer p, .footer a, .product-subtext { color: {{ $palette['muted'] }}; }
.subcopy { border-top: 1px solid {{ $palette['border'] }}; color: {{ $palette['muted'] }}; }
.button-primary, .button-blue { background-color: {{ $palette['button'] }}; border-color: {{ $palette['button'] }}; border-radius: 9px; color: #fff; }
.panel { border-color: #3b82f6; }
.panel-content, .panel-content p { background-color: {{ $palette['code_background'] }}; color: {{ $palette['accent'] }}; }
.product-card, .product-price, .header, .footer, .table th { border-color: {{ $palette['border'] }}; }
.table td { color: {{ $palette['text'] }}; }
.product-price { background-color: {{ $palette['code_background'] }}; color: {{ $palette['text'] }}; box-shadow: none; }
