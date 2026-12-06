<?php

namespace Tests\Unit\Services;

use App\Services\SearchLeadPrice;
use Tests\TestCase;

class SearchLeadPriceTest extends TestCase
{
    public function test_a_labelled_price_retains_its_published_currency(): void
    {
        $this->freezeTime();

        $this->assertSame([
            'price' => 1299.90, 'currency' => 'PLN', 'source' => 'SearXNG', 'read_at' => now()->toIso8601String(),
        ], SearchLeadPrice::fromSnippet('Oferta. <b>Cena:</b> 1&nbsp;299,90 zł.', 'SearXNG'));
        $this->assertSame('EUR', SearchLeadPrice::fromSnippet('Price: EUR 54.99', 'Tavily')['currency']);
    }

    public function test_shipping_ranges_and_ambiguous_prices_are_ignored(): void
    {
        foreach ([
            'Dostawa 12,99 zł',
            'Cena od 230 PLN',
            'Cena: 230 PLN - 300',
            'Cena: 230 PLN, cena regularna 600 PLN',
            'Cena: 230 PLN plus wysyłka 20 zł',
            'Cena: $230',
            'Cena: 25,00 zł / miesiąc',
        ] as $excerpt) {
            $this->assertNull(SearchLeadPrice::fromSnippet($excerpt, 'Brave'), $excerpt);
        }
    }
}
