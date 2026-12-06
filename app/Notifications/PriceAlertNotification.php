<?php

namespace App\Notifications;

use App\Models\Price;
use App\Models\Product;
use App\Models\Url;
use App\Models\User;
use App\Notifications\Messages\DiscordProductMessage;
use App\Notifications\Messages\GenericNotificationMessage;
use App\Services\CurrencyConverter;
use App\Services\Helpers\NotificationsHelper;
use Carbon\CarbonInterface;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification as DatabaseNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use NotificationChannels\Pushover\PushoverMessage;

class PriceAlertNotification extends Notification
{
    // use Queueable;

    protected string $ctaText = 'View price history';

    protected ?Product $product;

    protected bool $isTest = false;

    /**
     * Create a new notification instance.
     *
     * @param  ?float  $previousPrice  set for a price change alert, so the message can say "increase" or "drop"
     * @param  ?Price  $price  the price that triggered the alert
     */
    public function __construct(protected Url $url, protected ?float $previousPrice = null, protected ?Price $price = null)
    {
        $this->product = $url->product;
    }

    /**
     * Mark as a test so the title makes it clear no real price change happened.
     */
    public function asTest(): static
    {
        $this->isTest = true;

        return $this;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return NotificationsHelper::getEnabledChannels($notifiable)
            ->push('database')
            ->toArray();
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->theme('cenowiec')
            ->subject($this->getTitle($notifiable))
            ->markdown('mail.price-change-notification', [...$this->toArray($notifiable), 'mailTheme' => \App\Services\Mail\MailAppearance::forUser($notifiable)]);
    }

    public function toDatabase($notifiable): array
    {
        return \App\Services\Localization\UiNotification::localized(fn () => $this->databaseData($notifiable));
    }

    protected function databaseData($notifiable): array
    {
        return DatabaseNotification::make()
            ->title($this->getTitle($notifiable))
            ->body($this->getDatabaseBody($notifiable))
            ->status('success')
            ->actions([
                Action::make('view')
                    ->url(parse_url($this->getUrl(), PHP_URL_PATH), false)
                    ->label(__('View product')),
                Action::make('buy')
                    ->url($this->url->buy_url, true)
                    ->label(__('Buy')),
            ])
            ->getDatabaseMessage();
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->getTitle($notifiable),
            'summary' => $this->getSummary($notifiable),
            'buyUrl' => $this->url->buy_url,
            'buyText' => __('Buy now from :store', ['store' => $this->url->store_name]),
            'storeName' => $this->url->store_name,
            'productUrl' => $this->getUrl(),
            'productName' => Str::limit(($this->product->title ?? 'Unknown product'), 100),
            'imgUrl' => $this->product?->absoluteImageUrl(),
            'newPrice' => $this->getPriceFormatted($notifiable),
            'targetPrice' => $this->getTargetPriceFormatted($notifiable),
            'priceBreakdown' => $this->getPriceBreakdown(),
            'averagePrice' => $this->product?->formattedPriceAggregates($notifiable instanceof User ? $notifiable : null)->get('avg'),
        ];
    }

    public function toPushover($notifiable)
    {
        return PushoverMessage::create($this->getSummaryWithTarget($notifiable))
            ->title($this->getTitle($notifiable))
            ->url($this->getUrl(), $this->ctaText);
    }

    public function toGotify($notifiable)
    {
        return GenericNotificationMessage::create($this->getSummaryWithTarget($notifiable))
            ->title($this->getTitle($notifiable))
            ->url($this->getUrl())
            ->priority(5);
    }

    public function toApprise($notifiable)
    {
        return GenericNotificationMessage::create($this->getSummaryWithTarget($notifiable))
            ->title($this->getTitle($notifiable))
            ->url($this->getUrl())
            ->priority(5);
    }

    public function toTelegram($notifiable)
    {
        return GenericNotificationMessage::create($this->getSummaryWithTarget($notifiable))
            ->title($this->getTitle($notifiable))
            ->url($this->getUrl())
            ->priority(5);
    }

    public function toDiscord($notifiable): DiscordProductMessage
    {
        $message = DiscordProductMessage::forPriceAlert($this->url, $this->price, $notifiable instanceof User ? $notifiable : null);

        if ($breakdown = $this->getPriceBreakdown()) {
            $message->field(__('Price breakdown'), $breakdown, false);
        }

        return $this->isTest ? $message->asTest() : $message;
    }

    public function toNtfy($notifiable)
    {
        return GenericNotificationMessage::create($this->getSummaryWithTarget($notifiable))
            ->title($this->getTitle($notifiable))
            ->url($this->getUrl())
            ->priority(5);
    }

    protected function getTitle(?object $notifiable = null): string
    {
        return ($this->isTest ? __('Test').': ' : '').__('Price :change: :product (:price)', [
            'change' => $this->getChangeType(),
            'product' => $this->url->product_name_short,
            'price' => $this->getPriceFormatted($notifiable),
        ]);
    }

    protected function getSummary(?object $notifiable = null): string
    {
        $summary = __(':store has had a price :change for :product - :price', [
            'product' => $this->url->product_name_short,
            'store' => $this->url->store_name,
            'change' => $this->getChangeType(),
            'price' => $this->getPriceFormatted($notifiable),
        ]);

        if (! is_null($this->previousPrice)) {
            $summary .= __(' (was :price)', ['price' => $this->formatAmount(
                $this->previousPrice,
                $this->price ? $this->url->previousPrice($this->price)?->created_at : null,
                $notifiable,
            )]);
        }

        if ($breakdown = $this->getPriceBreakdown()) {
            $summary .= "\n".$breakdown;
        }

        return $summary;
    }

    protected function getSummaryWithTarget(?object $notifiable = null): string
    {
        $summary = $this->getSummary($notifiable);
        $target = $this->getTargetPriceFormatted($notifiable);

        return $target === null ? $summary : $summary."\n".__('Target price :price', ['price' => $target]);
    }

    protected function getDatabaseBody(?object $notifiable = null): string
    {
        $summary = $this->getSummaryWithTarget($notifiable);

        return str_contains($summary, "\n") ? nl2br(e($summary), false) : $summary;
    }

    protected function getTargetPriceFormatted(?object $notifiable = null): ?string
    {
        if ($this->product === null || (float) $this->product->notify_price <= 0) {
            return null;
        }

        return $this->product->formattedTargetPrice(
            $notifiable instanceof User ? $notifiable : null,
            $this->getObservedPrice()?->created_at,
        );
    }

    /**
     * "(page €324.80 + €10.92 tax + €7.65 shipping)" when the store adjusted the page price.
     */
    protected function getPriceBreakdown(): ?string
    {
        $adjusted = $this->getObservedPrice()?->adjusted_price;

        if (! $adjusted?->isAdjusted()) {
            return null;
        }

        return __('(page :breakdown)', [
            'breakdown' => $adjusted->describe($this->url->store?->locale, $this->url->store?->currency),
        ]);
    }

    protected function getPriceFormatted(?object $notifiable = null): string
    {
        $price = $this->getObservedPrice();

        return $this->formatAmount((float) ($price->price ?? 0), $price?->created_at, $notifiable);
    }

    private function getObservedPrice(): ?Price
    {
        /** @var ?Price $price */
        $price = $this->price ?? $this->url->latestPrice()->first();

        return $price;
    }

    private function formatAmount(float $amount, ?CarbonInterface $date, ?object $notifiable): string
    {
        return CurrencyConverter::new()->offerPrice(
            $amount,
            $this->url->store?->currency,
            $this->url->store?->locale,
            $date,
            $notifiable instanceof User ? $notifiable : null,
            originalFirst: false,
        )->text();
    }

    protected function getChangeType(): string
    {
        // A newer price can be saved before the notification is rendered.
        /** @var ?Price $latest */
        $latest = $this->price ?? $this->url->prices()->reorder('id', 'desc')->first();
        $latestPrice = $latest?->price;

        return ! is_null($this->previousPrice) && ! is_null($latestPrice) && (float) $latestPrice > $this->previousPrice
            ? __('increase')
            : __('drop');
    }

    protected function getUrl(): string
    {
        return $this->url->buy_url;
    }
}
