<x-mail::message :mail-theme="$mailTheme ?? 'system'">

<table class="product-card" width="100%" cellpadding="0" cellspacing="20" role="presentation">
@if($imgUrl)
<tr>
<td align="center" style="max-height: 200px" class="product-image">
<a href="{{ $productUrl }}"><img src="{{ $imgUrl }}" alt="{{ $productName }}" /></a>
</td>
</tr>
@endif
<tr>
<td align="center">
@if(count($offers ?? []) > 1)
<p>{{ $summary }}</p>
@else
<p>
<strong>{{ $storeName }}</strong>
{{ __('has this product back in stock') }}
<br />
<a href="{{ $productUrl }}">{{ $productName }}</a>.
</p>
@endif
</td>
</tr>
</table>

<div class="product-actions">
@if(count($offers ?? []) > 1)
@foreach($offers as $offer)
<p><a href="{{ $offer['url'] }}">{{ $offer['label'] }}</a></p>
@endforeach
<x-mail::button :url="$productUrl" color="primary">
{{ __('View product') }}
</x-mail::button>
@else
<x-mail::button :url="$buyUrl" color="primary">
{{ $buyText }}
</x-mail::button>
@endif
</div>

</x-mail::message>
