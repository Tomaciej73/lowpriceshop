<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\AppSettingsPage;
use App\Models\User;
use App\Services\Diagnostics\MailDiagnostics;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class ToastDurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_statuses_use_the_central_duration_and_explicit_persistent_payloads_render_with_that_limit(): void
    {
        foreach (['success', 'info', 'warning', 'danger'] as $status) {
            $this->assertSame(5000, Notification::make()->status($status)->getDuration());
        }
        Notification::make('persistent-toast')->title('Test persistent payload')->persistent()->send();
        Livewire::test(Notifications::class)->assertSee('Test persistent payload')
            ->assertSeeHtml('data-toast-duration="5000"');
    }

    public function test_duration_is_taken_from_configuration_instead_of_local_message_constants(): void
    {
        config(['cenowiec.toast_duration_ms' => 7300]);
        $this->assertSame(7300, Notification::make()->getDuration());
        Notification::make()->title('Configured duration')->duration(20000)->send();
        Livewire::test(Notifications::class)->assertSeeHtml('data-toast-duration="7300"');
    }

    public function test_smtp_tls_diagnostic_result_is_a_timed_toast(): void
    {
        Mail::fake();
        $this->actingAs(User::factory()->admin()->create());
        $this->mock(MailDiagnostics::class)->shouldReceive('report')->once()->with(true)
            ->andReturn(['ostrzezenia' => [], 'tls' => ['wynik' => 'poprawny']]);
        Livewire::test(AppSettingsPage::class)->call('checkMailConfiguration')
            ->assertNotified(Notification::make()->title(__('SMTP and TLS configuration is valid'))
                ->body(__('No email was sent. The connection and server certificate were checked.'))->success());
        Mail::assertNothingSent();
    }

    public function test_database_inbox_messages_remain_persistent(): void
    {
        $user = User::factory()->create();
        Notification::make()->title('Persistent inbox entry')->sendToDatabase($user);
        $stored = $user->notifications()->sole();
        $this->assertSame('persistent', Notification::fromDatabase($stored)->getDuration());
    }
}
