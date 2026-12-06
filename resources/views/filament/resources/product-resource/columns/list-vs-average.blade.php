@php
    $card = \App\Dto\ProductCardDto::for($getRecord(), auth()->user());
@endphp
<div class="pb-list-num">
    <span class="pb-list-delta pb-tone-{{ $card->priceTone }}">{{ $card->deltaPercent ?? '-' }}</span>
</div>
