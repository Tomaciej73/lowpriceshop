<?php

namespace Tests\Feature\Mail;

use App\Filament\Pages\Register;
use App\Livewire\UiAppearance;
use App\Mail\AccountSecurityMail;
use App\Models\AccountChallenge;
use App\Models\AccountMailDelivery;
use App\Models\Url;
use App\Models\User;
use App\Notifications\PriceAlertNotification;
use App\Notifications\StockAlertNotification;
use App\Services\Accounts\AccountSecurity;
use App\Services\Mail\MailAppearance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class MailAppearanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Queue::fake();
    }

    public function test_theme_switch_saves_only_the_current_users_preference_and_rejects_unknown_values(): void
    {
        $user = User::factory()->create(['settings' => ['notifications' => ['mail' => ['enabled' => true]]]]);
        $other = User::factory()->create();
        $this->actingAs($user);
        Livewire::test(UiAppearance::class)->call('setTheme', 'dark')->call('setTheme', '<invalid>');
        $this->assertSame('dark', $user->fresh()->ui_theme);
        $this->assertSame('system', $other->fresh()->ui_theme);
        $this->assertSame($user->settings, $user->fresh()->settings);
        $this->assertSame('dark', session('ui_theme'));
    }

    public function test_registration_uses_the_guests_theme_for_the_account_and_activation_email(): void
    {
        Livewire::test(UiAppearance::class)->call('setTheme', 'light');
        Livewire::test(Register::class)->fillForm([
            'name' => 'Anna', 'email' => 'anna@example.test',
            'password' => 'Test-password-2026!', 'passwordConfirmation' => 'Test-password-2026!',
        ])->call('register')->assertHasNoFormErrors();
        $this->assertSame('light', User::sole()->ui_theme);
        $this->assertSame('light', AccountMailDelivery::sole()->payload['theme']);
    }

    public function test_anonymous_reset_uses_the_recipients_saved_theme_and_outbox_preserves_it(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['ui_theme' => 'dark'])->save();
        session()->put('ui_theme', 'light');
        config(['account_security.response_ms' => 0, 'account_security.jitter_ms' => 0]);
        app(AccountSecurity::class)->requestPasswordReset($user->email);
        $user->forceFill(['ui_theme' => 'light'])->save();
        $this->assertSame('dark', AccountMailDelivery::sole()->payload['theme']);
    }

    public function test_account_emails_render_readable_inline_palettes_and_optional_automatic_dark_mode(): void
    {
        foreach (['light', 'dark', 'system'] as $theme) {
            $mail = new AccountSecurityMail([
                'type' => AccountChallenge::VERIFY, 'verification_reason' => 'email_change',
                'theme' => $theme, 'email' => 'new@example.test', 'locale' => 'pl',
                'code' => '123456', 'url' => config('app.url').'/confirm#token='.str_repeat('a', 64), 'minutes' => 10,
            ]);
            $html = $mail->render();
            $this->assertStringContainsString('data-mail-theme="'.$theme.'"', $html);
            $this->assertStringContainsString('background-color:'.MailAppearance::palette($theme)['surface'], $html);
            $this->assertStringContainsString('Potwierdź nowy adres e-mail', $html);
            $this->assertStringNotContainsString('<script', $html);
            $this->assertSame($theme === 'system', str_contains($html, 'prefers-color-scheme: dark'));
        }
    }

    public function test_price_and_stock_notifications_use_the_recipients_theme_including_markdown_layout(): void
    {
        $user = User::factory()->create();
        $url = Url::factory()->withPrices([120, 100])->create();
        foreach (['light', 'dark', 'system'] as $theme) {
            $user->forceFill(['ui_theme' => $theme]);
            foreach ([new PriceAlertNotification($url), new StockAlertNotification($url)] as $notification) {
                $message = $notification->toMail($user);
                $html = (string) app(Markdown::class)->theme($message->theme)->render($message->markdown, $message->data());
                $this->assertStringContainsString('data-mail-theme="'.$theme.'"', $html);
                $this->assertStringContainsString('background-color: '.MailAppearance::palette($theme)['surface'], $html);
                $this->assertSame($theme === 'system', str_contains($html, 'prefers-color-scheme: dark'));
                $this->assertStringNotContainsString('<script', $html);
            }
        }
    }
}
