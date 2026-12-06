<?php

namespace App\Filament\Resources\ProductResource\Widgets;

use App\Filament\Traits\HasLoadingMessage;
use App\Models\Product;
use App\Models\Url;
use App\Providers\Filament\AdminPanelProvider;
use App\Services\CurrencyConverter;
use Filament\Support\Colors\Color;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * @property Product $record
 */
class PriceHistoryChart extends ChartWidget
{
    use HasLoadingMessage;

    public function getLoadingMessage(): string
    {
        return __('Loading the price chart…');
    }

    /**
     * Store line colours. They avoid teal (brand and good price), green, rose (bad price),
     * violet (alerts) and amber (system health), so each colour keeps one meaning.
     */
    const CHART_COLORS = [
        Color::Blue,
        Color::Orange,
        Color::Cyan,
        Color::Fuchsia,
        Color::Indigo,
        Color::Lime,
        Color::Sky,
        Color::Stone,
    ];

    public Model|Product|null $record = null;

    protected static ?string $maxHeight = '300px';

    protected static ?string $heading = 'Price by store';

    public function getHeading(): string|Htmlable|null
    {
        return __(static::$heading);
    }

    protected static ?string $pollingInterval = null;

    /**
     * Redraw the chart when prices are deleted in the "History" tab.
     *
     * @var array<string, string>
     */
    protected $listeners = [
        PriceHistoryTable::UPDATED_EVENT => 'updateChartData',
    ];

    public ?string $filter = 'unit_price';

    protected function getFilters(): ?array
    {
        return [
            'unit_price' => __('Unit Price'),
            'retail_price' => __('Retail Price'),
        ];
    }

    protected function getData(): array
    {
        $showUnitPrice = $this->filter === 'unit_price';
        $history = $this->record->getPriceHistoryCached($showUnitPrice ? 'unit_price' : 'price');

        $datasets = [];
        $converter = CurrencyConverter::new();
        $viewer = auth()->user();
        $urlIds = $history->keys()->sort()->values()->all();
        $urls = Url::query()->with('store')->whereKey($urlIds)->oldest('id')->get();
        $cached = $this->record->getPriceCache()->keyBy(fn ($price) => $price->getUrlId());
        $currencies = $urls->mapWithKeys(function (Url $url) use ($cached, $converter, $showUnitPrice): array {
            $iso = $url->store->currency ?? $converter->targetCurrency();
            $currency = $showUnitPrice
                ? ($converter->shouldConvert($iso) ? $converter->targetCurrency() : $iso)
                : ($cached->get($url->id)?->getCurrency() ?? $iso);

            return [$url->id => $currency];
        });
        $commonCurrency = $converter->comparisonCurrency($viewer, $currencies);
        $chartCurrencies = [];

        foreach ($urls as $url) {
            $data = $history->get($url->id);
            $source = $currencies->get($url->id);
            $currency = $commonCurrency ?? $converter->comparisonCurrency($viewer, [$source]) ?? $source;
            if ($source !== $currency) {
                $data = $data->map(fn (mixed $value, string $date): ?float => $converter->convertBetween((float) $value, $source, $currency, $date));
                $history->put($url->id, $data);
            }
            $chartCurrencies[$currency] = $currency;
            $color = self::storeColor($url->id, $urlIds);

            $datasets[] = [
                'label' => $url->store?->name,
                'data' => $data,
                'yAxisID' => 'y'.$currency,
                'backgroundColor' => 'rgba('.$color.', 0.4)',
                'borderColor' => 'rgba('.$color.', 0.9)',
                // Store lines are not filled. Filled areas stack and hide the
                // best-price and average lines.
                'fill' => false,
                'tension' => 0.2,
            ];
        }

        $labels = $this->getLabels($history);
        if ($commonCurrency === null) {
            return ['datasets' => $datasets, 'labels' => $labels, 'currencies' => array_values($chartCurrencies)];
        }

        // Daily best = lowest price across all stores per day, using the SAME
        // column ($history respects the unit/retail filter) so the line stays
        // consistent with the per-store datasets.
        $bestByDate = [];
        foreach ($history as $urlHistory) {
            foreach ($urlHistory as $date => $price) {
                if ($price <= 0) {
                    continue;
                }
                $bestByDate[$date] = isset($bestByDate[$date]) ? min($bestByDate[$date], $price) : $price;
            }
        }

        $datasets[] = [
            'label' => __('Best price'),
            'yAxisID' => 'y'.$commonCurrency,
            'data' => collect($labels)->map(fn (string $date) => $bestByDate[$date] ?? null)->all(),
            'borderColor' => 'rgba('.AdminPanelProvider::PRIMARY_COLOR[600].', 1)',
            'backgroundColor' => 'rgba('.AdminPanelProvider::PRIMARY_COLOR[600].', 0)',
            'borderWidth' => 3,
            'tension' => 0.2,
            'fill' => false,
            'spanGaps' => true,
        ];

        // Flat average line, from the same prices as the best-price line.
        $bestPrices = array_filter($bestByDate, fn ($price): bool => $price !== null && $price > 0);
        if ($bestPrices !== []) {
            $datasets[] = [
                'label' => __('Average'),
                'yAxisID' => 'y'.$commonCurrency,
                'data' => array_fill(0, count($labels), round(array_sum($bestPrices) / count($bestPrices), 2)),
                'borderColor' => 'rgba('.Color::Zinc[400].', 0.9)',
                'backgroundColor' => 'rgba(0, 0, 0, 0)',
                'borderWidth' => 1,
                'borderDash' => [5, 5],
                'pointRadius' => 0,
                'fill' => false,
            ];
        }

        // The target uses the same unit as every other dataset on this axis.
        $targetCurrency = $this->record->targetPriceCurrency();
        if ($this->record->notify_price !== null && $converter->convertBetween(1, $targetCurrency, $commonCurrency) !== null) {
            $target = (float) $this->record->notify_price;
            $datasets[] = [
                'label' => __('Your target'),
                'yAxisID' => 'y'.$commonCurrency,
                'data' => array_map(fn (string $date): ?float => $converter->convertBetween($target, $targetCurrency, $commonCurrency, $date), $labels),
                'borderColor' => 'rgba('.Color::Violet[600].', 0.9)',
                'backgroundColor' => 'rgba(0, 0, 0, 0)',
                'borderWidth' => 1,
                'borderDash' => [5, 5],
                'pointRadius' => 0,
                'fill' => false,
            ];
        }

        return [
            'datasets' => $datasets,
            'labels' => $labels,
            'currencies' => array_values($chartCurrencies),
        ];
    }

    protected function getOptions(): array
    {
        return [
            'scales' => [
                'x' => [
                    'type' => 'timeseries',
                    'ticks' => [
                        'stepSize' => 5,
                    ],
                    'time' => [
                        'unit' => 'day',
                    ],
                ],
                ...collect($this->getCachedData()['currencies'] ?? [])->mapWithKeys(fn (string $currency, int $index): array => [
                    'y'.$currency => [
                        'type' => 'linear',
                        'position' => $index === 0 ? 'left' : 'right',
                        'title' => ['display' => true, 'text' => $currency],
                        'ticks' => ['count' => 5],
                        'grid' => ['drawOnChartArea' => $index === 0],
                    ],
                ])->all(),
            ],
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getLabels(Collection $history): array
    {
        return $history->map(fn ($prices) => $prices->keys())
            ->flatten()
            ->unique()
            ->sort()
            ->values()
            ->toArray();
    }

    /**
     * The line colour of one listing, as "r, g, b". Colours follow the listing
     * id, so a store keeps its colour on every Insights card.
     *
     * @param  list<int>  $urlIds  the ids of every listing in the chart
     */
    public static function storeColor(int $urlId, array $urlIds): string
    {
        $sorted = $urlIds;
        sort($sorted);
        $index = array_search($urlId, $sorted, true);

        return $index !== false && isset(self::CHART_COLORS[$index])
            ? self::CHART_COLORS[$index][500]
            : Color::Gray[500];
    }
}
