<?php

namespace Tests\Feature\Diagnostics;

use App\Filament\Pages\Login;
use App\Filament\Pages\Register;
use App\Filament\Resources\LogMessageResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Logging\EnrichAuditContext;
use App\Logging\RedactSensitiveData;
use App\Models\User;
use App\Services\Diagnostics\AuditEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;
use Yoeriboven\LaravelLogDb\Models\LogMessage;

class AuditIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Queue::fake();
        config(['diagnostics.audit_models' => false, 'account_security.response_ms' => 0, 'account_security.jitter_ms' => 0]);
        Log::setDefaultDriver('db');
    }

    private function person(array $overrides = []): User
    {
        return User::factory()->admin()->create(array_replace(['name' => 'Administrator', 'full_name' => 'Jan Kowalski',
            'email' => 'jan@example.test', 'phone' => '+48 501 234 567'], $overrides));
    }

    private function audit(string $event): array
    {
        return LogMessage::where('context->event', $event)->latest('id')->firstOrFail()->context['audit'];
    }

    public function test_login_keeps_a_full_event_time_identity_even_after_profile_changes(): void
    {
        $user = $this->person();
        config(['mail.mailers.smtp.username' => $user->email]);
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])->call('authenticate')->assertHasNoFormErrors();
        $audit = $this->audit('auth.login');
        $this->assertSame($user->id, $audit['actor']['id']);
        $this->assertSame('Jan Kowalski', $audit['actor']['full_name']);
        $this->assertSame('jan@example.test', $audit['actor']['email']);
        $this->assertSame('+48 501 234 567', $audit['actor']['phone']);
        $this->assertTrue($audit['actor']['authenticated']);
        $this->assertSame('sign_in', $audit['intent']['action']);
        $this->assertSame('succeeded', $audit['result']['status']);
        $user->update(['full_name' => 'Nowa nazwa', 'phone' => '+48 600 100 200']);
        $this->assertSame($audit, $this->audit('auth.login'));
    }

    public function test_failed_login_has_an_unverified_actor_and_a_separate_target_account_without_the_password(): void
    {
        $user = $this->person();
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'Never-store-this-password!'])
            ->call('authenticate')->assertHasFormErrors(['email']);
        $audit = $this->audit('auth.failed');
        $this->assertNull($audit['actor']['id']);
        $this->assertSame('guest', $audit['actor']['type']);
        $this->assertFalse($audit['actor']['authenticated']);
        $this->assertSame($user->id, $audit['subject']['id']);
        $this->assertSame('Jan Kowalski', $audit['subject']['full_name']);
        $this->assertSame($user->email, $audit['intent']['claimed_email']);
        $this->assertSame('rejected', $audit['result']['status']);
        $this->assertSame('invalid_credentials', $audit['result']['reason']);
        $this->assertFalse($audit['result']['primary_factor_verified']);
        $this->assertStringNotContainsString('Never-store-this-password!', LogMessage::all()->toJson());
        $this->assertSame(0, LogMessage::where('context->event', 'account.validation_failed')->count());
    }

    public function test_unknown_login_does_not_invent_an_account_identity(): void
    {
        Livewire::test(Login::class)->fillForm(['email' => 'unknown@example.test', 'password' => 'Wrong-password!'])
            ->call('authenticate')->assertHasFormErrors(['email']);
        $audit = $this->audit('auth.failed');
        $this->assertNull($audit['actor']['id']);
        $this->assertNull($audit['subject']);
        $this->assertSame('unknown@example.test', $audit['intent']['claimed_email']);
    }

    public function test_correct_password_for_an_unverified_account_is_pending_activation_not_a_bad_password(): void
    {
        $user = $this->person(['email_verified_at' => null]);
        Livewire::test(Login::class)->fillForm(['email' => $user->email, 'password' => 'password'])
            ->call('authenticate')->assertHasNoFormErrors()->assertRedirect(route('filament.admin.auth.verify-email'));
        $audit = $this->audit('auth.failed');
        $this->assertSame('pending_verification', $audit['result']['status']);
        $this->assertSame('email_verification_required', $audit['result']['reason']);
        $this->assertTrue($audit['result']['primary_factor_verified']);
        $this->assertGuest();
    }

    public function test_logout_keeps_the_identity_after_the_guard_clears_its_user(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        auth()->logout();
        $this->assertGuest();
        $audit = $this->audit('auth.logout');
        $this->assertSame($user->email, $audit['actor']['email']);
        $this->assertSame('Jan Kowalski', $audit['actor']['full_name']);
        $this->assertSame('succeeded', $audit['result']['status']);
    }

    public function test_rejected_edit_keeps_actor_intent_and_validation_errors_but_no_credentials_or_writes(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        Livewire::test(EditUser::class, ['record' => $user->id])->fillForm(['name' => 'Attempted display name', 'phone' => 'invalid phone',
            'password' => 'Never-store-this-password!', 'passwordConfirmation' => 'Never-store-this-password!', 'current_password' => 'password'])
            ->call('save')->assertHasFormErrors(['phone']);
        $audit = $this->audit('account.validation_failed');
        $this->assertSame('Jan Kowalski', $audit['actor']['full_name']);
        $this->assertSame($user->id, $audit['entity']['id']);
        $this->assertSame('save', $audit['intent']['action']);
        $this->assertSame('Attempted display name', $audit['intent']['attempted_values']['name']);
        $this->assertSame('[ukryto]', $audit['intent']['attempted_values']['password']);
        $this->assertSame('[ukryto]', $audit['intent']['attempted_values']['current_password']);
        $this->assertArrayHasKey('data.phone', $audit['intent']['validation_errors']);
        $this->assertSame('rejected', $audit['result']['status']);
        $this->assertSame('Administrator', $user->fresh()->name);
        $this->assertStringNotContainsString('Never-store-this-password!', LogMessage::all()->toJson());
    }

    public function test_optional_contact_fields_can_be_registered_and_edited_with_validation(): void
    {
        Livewire::test(Register::class)->fillForm(['name' => 'Alias', 'full_name' => '  Anna Kowalska  ', 'phone' => '+48 (501) 222-333',
            'email' => 'anna@example.test', 'password' => 'Registration-password!', 'passwordConfirmation' => 'Registration-password!'])
            ->call('register')->assertHasNoFormErrors();
        $user = User::where('email', 'anna@example.test')->sole();
        $this->assertSame('Anna Kowalska', $user->full_name);
        $this->assertSame('+48 (501) 222-333', $user->phone);
        $admin = $this->person();
        $this->actingAs($admin);
        config(['diagnostics.audit_models' => true]);
        Livewire::test(EditUser::class, ['record' => $user->id])->fillForm(['full_name' => 'Anna Nowak', 'phone' => '+48 501 333 444'])
            ->call('save')->assertHasNoFormErrors();
        $audit = $this->audit('model.updated');
        $this->assertSame($admin->email, $audit['actor']['email']);
        $this->assertSame('Anna Kowalska', $audit['changes']['full_name']['before']);
        $this->assertSame('Anna Nowak', $audit['changes']['full_name']['after']);
        $this->assertSame('+48 501 333 444', $audit['changes']['phone']['after']);
        $this->assertSame('succeeded', $audit['result']['status']);
    }

    public function test_failed_mail_preparation_keeps_a_failed_attempt_and_no_successful_profile_change(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        config(['diagnostics.audit_models' => true]);
        $this->mock(\App\Services\Accounts\AccountMailOutbox::class)->shouldReceive('ensureMailAvailable')->once()
            ->andThrow(new \RuntimeException('SMTP connection refused password=Must-not-leak'));
        Livewire::test(EditUser::class, ['record' => $user->id])
            ->fillForm(['full_name' => 'Attempted full name', 'email' => 'new@example.test', 'current_password' => 'password'])
            ->call('save')->assertHasFormErrors(['email']);
        $audit = $this->audit('operation.failed');
        $this->assertSame($user->email, $audit['actor']['email']);
        $this->assertSame('save', $audit['intent']['action']);
        $this->assertSame('new@example.test', $audit['intent']['attempted_values']['email']);
        $this->assertSame('failed', $audit['result']['status']);
        $this->assertSame('smtp_connection', $audit['result']['reason']);
        $this->assertSame('Jan Kowalski', $user->fresh()->full_name);
        $this->assertNull($user->fresh()->pending_email);
        $this->assertSame(0, LogMessage::where('context->event', 'model.updated')->count());
        $this->assertStringNotContainsString('Must-not-leak', LogMessage::all()->toJson());
    }

    public function test_old_login_is_enriched_from_current_profile_without_rewriting_history(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        $context = ['event' => 'auth.login', 'actor_id' => $user->id, 'guard' => 'web'];
        $record = LogMessage::create(['message' => 'Użytkownik #'.$user->id.' zalogował się.', 'level' => 200, 'level_name' => 'INFO',
            'logged_at' => now()->subDay(), 'context' => $context, 'extra' => []]);
        $storedContext = $record->fresh()->getRawOriginal('context');
        $page = Livewire::test(LogMessageResource\Pages\ViewLogMessage::class, ['record' => $record->id])
            ->assertSee('Jan Kowalski')->assertSee($user->email)->assertSee($user->phone)
            ->assertSee(__('Missing identity fields in this older entry come from the current profile. They may differ from the data at the time of the event. The stored entry has not been changed.'));
        $audit = json_decode($page->instance()->detailsJson(), true)['context']['audit'];
        $this->assertSame('partly_current_profile', $audit['actor']['identity_source']);
        $this->assertSame('succeeded', $audit['result']['status']);
        $this->assertSame($storedContext, $record->fresh()->getRawOriginal('context'));
        $this->actingAs(User::factory()->create());
        $this->get(LogMessageResource::getUrl('view', ['record' => $record->id]))->assertForbidden();
    }

    public function test_legacy_failed_login_does_not_blame_the_owner_of_the_target_account(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        $record = LogMessage::create(['message' => 'Old failed login', 'level' => 300, 'level_name' => 'WARNING', 'logged_at' => now(),
            'context' => ['event' => 'auth.failed', 'actor_id' => $user->id], 'extra' => []]);
        $page = Livewire::test(LogMessageResource\Pages\ViewLogMessage::class, ['record' => $record->id]);
        $audit = json_decode($page->instance()->detailsJson(), true)['context']['audit'];
        $this->assertNull($audit['actor']['id']);
        $this->assertSame($user->email, $audit['subject']['email']);
        $this->assertSame('rejected', $audit['result']['status']);
    }

    public function test_unknown_info_event_is_not_presented_as_success(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        Log::info('Informacja diagnostyczna.', ['event' => 'custom.diagnostic']);
        $audit = $this->audit('custom.diagnostic');
        $this->assertSame('recorded', $audit['result']['status']);
    }

    private function queue(): SyncQueue
    {
        $queue = new SyncQueue;
        $queue->setContainer(app());
        $queue->setConnectionName('sync');
        return $queue;
    }

    public function test_jobs_keep_the_initiator_and_do_not_leak_their_identity_into_the_next_job(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        $this->queue()->push(new ContactAuditJob);
        $started = $this->audit('queue.started');
        $finished = $this->audit('queue.finished');
        $this->assertSame($user->email, $started['actor']['email']);
        $this->assertSame('queued_initiator', $finished['actor']['identity_source']);
        $this->assertSame('succeeded', $finished['result']['status']);
        $this->assertSame('queue', $finished['source']['execution']['type']);
        $this->assertFalse(Context::hasHidden('audit.queue'));
        $this->assertFalse(Context::hasHidden('audit.execution'));
        auth()->logout();
        $this->queue()->push(new ContactAuditJob);
        $this->assertNull($this->audit('queue.finished')['actor']['id']);
    }

    public function test_failed_job_records_the_initiator_failure_and_cleans_up_its_context(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        try {
            $this->queue()->push(new ContactAuditJob(fail: true));
            $this->fail('The job should throw.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Test job failed', $error->getMessage());
        }
        $audit = $this->audit('queue.failed');
        $this->assertSame($user->email, $audit['actor']['email']);
        $this->assertSame('failed', $audit['result']['status']);
        $this->assertSame('Test job failed', $audit['result']['reason']);
        $this->assertFalse(Context::hasHidden('audit.queue'));
        $this->assertFalse(Context::hasHidden('audit.execution'));
        $this->assertFalse(Context::hasHidden('audit.queue_parents'));
    }

    public function test_nested_jobs_restore_the_parent_context(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        $this->queue()->push(new ContactAuditJob(nested: true));
        $audit = $this->audit('test.parent_restored');
        $this->assertSame($user->email, $audit['actor']['email']);
        $this->assertSame(ContactAuditJob::class, $audit['source']['execution']['job_type']);
        $this->assertFalse(Context::hasHidden('audit.queue'));
        $this->assertFalse(Context::hasHidden('audit.queue_parents'));
    }

    public function test_context_inherited_from_another_worker_is_not_restored_after_an_asynchronous_job(): void
    {
        $user = $this->person();
        Context::addHidden('audit.queue', ['initiator' => app(\App\Services\Diagnostics\AuditIdentity::class)->snapshot($user)]);
        Context::addHidden('audit.execution', ['type' => 'queue', 'job_type' => 'DifferentWorker', 'instance' => -1]);
        $this->queue()->push(new ContactAuditJob);
        $this->assertSame($user->email, $this->audit('queue.finished')['actor']['email']);
        $this->assertFalse(Context::hasHidden('audit.queue'));
        $this->assertFalse(Context::hasHidden('audit.execution'));
    }

    public function test_an_explicitly_failed_job_is_never_followed_by_a_successful_outcome(): void
    {
        $user = $this->person();
        $this->actingAs($user);
        $this->queue()->push(new ContactAuditJob(markFailed: true));
        $audit = $this->audit('queue.failed');
        $this->assertSame($user->email, $audit['actor']['email']);
        $this->assertSame('failed', $audit['result']['status']);
        $this->assertSame(0, LogMessage::where('context->event', 'queue.finished')->count());
        $this->assertFalse(Context::hasHidden('audit.queue'));
        $this->assertFalse(Context::hasHidden('audit.execution'));
    }

    public function test_ordinary_diagnostic_redaction_hides_phone_and_email_while_admin_audit_keeps_them(): void
    {
        $redactor = new RedactSensitiveData;
        $data = ['phone' => '+48 501 234 567', 'email' => 'jan@example.test'];
        $this->assertSame('[telefon ukryty]', $redactor->clean($data)['phone']);
        $this->assertStringNotContainsString('+48 501 234 567', $redactor->text(json_encode($data)));
        $this->assertStringNotContainsString('jan@example.test', $redactor->text(json_encode($data)));
        $this->actingAs($this->person());
        $record = new LogRecord(new \DateTimeImmutable, 'audit', Level::Info, 'Event', ['event' => 'test.event']);
        $enriched = (new EnrichAuditContext)($record);
        $twice = $redactor($redactor($enriched));
        $audit = $twice->context['audit']->jsonSerialize();
        $this->assertSame($data['email'], $audit['actor']['email']);
        $this->assertSame($data['phone'], $audit['actor']['phone']);
    }

    public function test_audit_enrichment_cannot_hide_the_original_error_when_its_data_source_fails(): void
    {
        $this->mock(AuditEvent::class)->shouldReceive('details')->andThrow(new \RuntimeException('Do not log this secret'));
        $record = new LogRecord(new \DateTimeImmutable, 'audit', Level::Error, 'Original error', ['event' => 'test.failure']);
        $result = (new EnrichAuditContext)($record);
        $this->assertSame('Original error', $result->message);
        $this->assertSame(\RuntimeException::class, $result->context['audit_enrichment_error']);
        $this->assertStringNotContainsString('Do not log this secret', json_encode($result->context));
    }
}

class ContactAuditJob implements ShouldQueue
{
    use \Illuminate\Queue\InteractsWithQueue;

    public function __construct(public bool $fail = false, public bool $nested = false, public bool $markFailed = false) {}

    public function handle(): void
    {
        if ($this->markFailed) {
            $this->fail(new \RuntimeException('Explicit test failure'));
            return;
        }
        if ($this->fail) {
            throw new \RuntimeException('Test job failed');
        }
        if ($this->nested) {
            $queue = new SyncQueue;
            $queue->setContainer(app());
            $queue->setConnectionName('sync');
            $queue->push(new self);
            Log::info('Przywrócono zadanie nadrzędne.', ['event' => 'test.parent_restored']);
        }
    }
}
