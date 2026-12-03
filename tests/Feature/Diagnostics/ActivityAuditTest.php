<?php

namespace Tests\Feature\Diagnostics;

use App\Filament\Resources\LogMessageResource;
use App\Logging\RedactSensitiveData;
use App\Models\Product;
use App\Models\ProductSource;
use App\Models\ProductTag;
use App\Models\Store;
use App\Models\Tag;
use App\Models\Url;
use App\Models\User;
use App\Services\Diagnostics\AuditDetails;
use App\Settings\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Yoeriboven\LaravelLogDb\Models\LogMessage;

class ActivityAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $administrator;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Queue::fake();
        config(['diagnostics.audit_models' => false]);
        $this->administrator = User::factory()->admin()->create(['name' => 'Administrator audytu']);
        $this->actingAs($this->administrator);
        Log::setDefaultDriver('db');
        config(['diagnostics.audit_models' => true]);
    }

    private function entries(string $entity, int|string $id)
    {
        return LogMessage::query()->where('context->entity', $entity)->where('context->entity_id', $id)->orderBy('id')->get();
    }

    public function test_nested_changes_keep_exact_business_values_but_never_passwords_or_integration_secrets(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test', 'settings' => ['notifications' => ['mail' => ['enabled' => false]]]]);
        $user->update(['email' => 'new@example.test', 'password' => 'Only-for-the-test-2026!',
            'settings' => ['notifications' => ['mail' => ['enabled' => true, 'password' => 'smtp-credential'],
                'telegram' => ['bot_token' => 'telegram-credential']]]]);
        $record = $this->entries('User', $user->id)->last();
        $audit = $record->context['audit'];
        $this->assertSame($this->administrator->id, $audit['actor']['id']);
        $this->assertSame('Administrator audytu', $audit['actor']['name']);
        $this->assertSame('old@example.test', $audit['changes']['email']['before']);
        $this->assertSame('new@example.test', $audit['changes']['email']['after']);
        $this->assertFalse($audit['changes']['settings.notifications.mail.enabled']['before']);
        $this->assertTrue($audit['changes']['settings.notifications.mail.enabled']['after']);
        $this->assertTrue($audit['changes']['password']['redacted']);
        $this->assertSame('[ukryto]', $audit['changes']['password']['after']);
        $json = json_encode($record->context);
        foreach (['Only-for-the-test-2026!', 'smtp-credential', 'telegram-credential', $user->password] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_each_save_captures_its_own_previous_values_and_actor_before_logout_and_commit(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        DB::transaction(function () use ($user): void {
            $user->update(['name' => 'Middle']);
            $user->update(['name' => 'After']);
            auth()->logout();
        });
        $changes = $this->entries('User', $user->id)->where('context.event', 'model.updated')->values();
        $this->assertCount(2, $changes);
        $this->assertSame('Before', data_get($changes[0]->context, 'audit.changes.name.before'));
        $this->assertSame('Middle', data_get($changes[0]->context, 'audit.changes.name.after'));
        $this->assertSame('Middle', data_get($changes[1]->context, 'audit.changes.name.before'));
        $this->assertSame('After', data_get($changes[1]->context, 'audit.changes.name.after'));
        foreach ($changes as $change) {
            $this->assertSame($this->administrator->id, $change->context['actor_id']);
        }
    }

    public function test_rolled_back_operations_and_timestamp_only_updates_do_not_create_audit_entries(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        $count = $this->entries('User', $user->id)->count();
        try {
            DB::transaction(function () use ($user): void {
                $user->update(['name' => 'Must roll back']);
                throw new \RuntimeException('Test rollback');
            });
        } catch (\RuntimeException) {}
        $user = $user->fresh();
        $this->travel(2)->seconds();
        $user->touch();
        $this->assertSame($count, $this->entries('User', $user->id)->count());
        $this->assertSame('Before', $user->fresh()->name);
    }

    public static function resources(): array
    {
        return [[User::class, 'name', 'Updated user'], [Store::class, 'name', 'Updated store'],
            [Product::class, 'title', 'Updated product'], [ProductSource::class, 'name', 'Updated source'],
            [Tag::class, 'name', 'Updated tag'], [Url::class, 'url', 'https://example.com/products/next']];
    }

    #[DataProvider('resources')]
    public function test_create_update_and_delete_keep_snapshots_for_each_resource(string $class, string $field, string $value): void
    {
        $model = $class::factory()->create();
        $id = $model->id;
        $original = $model->getRawOriginal($field);
        $model->update([$field => $value]);
        $model->delete();
        $records = $this->entries(class_basename($class), $id);
        $this->assertSame(['model.created', 'model.updated', 'model.deleted'], $records->pluck('context.event')->all());
        $this->assertNull(data_get($records[0]->context, 'audit.before'));
        $this->assertNotEmpty(data_get($records[0]->context, 'audit.after'));
        $this->assertSame($original, data_get($records[1]->context, 'audit.changes.'.$field.'.before'));
        $this->assertSame($value, data_get($records[1]->context, 'audit.changes.'.$field.'.after'));
        $this->assertSame($value, data_get($records[2]->context, 'audit.before.'.$field));
        $this->assertNull(data_get($records[2]->context, 'audit.after'));
    }

    public function test_application_settings_include_nested_before_and_after_values(): void
    {
        $settings = app(AppSettings::class);
        $previous = $settings->log_retention_days;
        $settings->log_retention_days = $previous + 1;
        $settings->save();
        $audit = LogMessage::where('context->event', 'settings.updated')->latest('id')->firstOrFail()->context['audit'];
        $this->assertSame($previous, $audit['changes']['log_retention_days']['before']);
        $this->assertSame($previous + 1, $audit['changes']['log_retention_days']['after']);
        $this->assertSame($this->administrator->id, $audit['actor']['id']);
    }

    public function test_tag_assignment_and_removal_and_api_key_creation_and_deletion_are_audited(): void
    {
        $product = Product::factory()->create(['user_id' => $this->administrator->id]);
        $tag = Tag::factory()->create(['user_id' => $this->administrator->id]);
        $product->tags()->sync([$tag->id]);
        $product->tags()->detach($tag->id);
        $pivotRecords = $this->entries(class_basename(ProductTag::class), $product->id.':'.$tag->id);
        $this->assertSame(['model.created', 'model.deleted'], $pivotRecords->pluck('context.event')->all());
        $token = $this->administrator->createToken('Audit test', ['product:read']);
        $id = $token->accessToken->id;
        $token->accessToken->delete();
        $records = $this->entries('PersonalAccessToken', $id);
        $this->assertSame(['model.created', 'model.deleted'], $records->pluck('context.event')->all());
        $this->assertSame($this->administrator->id, data_get($records[0]->context, 'audit.after.tokenable_id'));
        $this->assertStringNotContainsString($token->plainTextToken, $records->toJson());
        $this->assertStringNotContainsString($token->accessToken->token, $records->toJson());
    }

    public function test_pretty_json_is_one_escaped_block_and_remains_admin_only(): void
    {
        $user = User::factory()->create(['name' => '<img src=x onerror=alert(1)>']);
        $record = $this->entries('User', $user->id)->last();
        $page = Livewire::test(LogMessageResource\Pages\ViewLogMessage::class, ['record' => $record->id]);
        $json = $page->instance()->detailsJson();
        $this->assertSame('model.created', json_decode($json, true, flags: JSON_THROW_ON_ERROR)['context']['event']);
        $this->assertStringContainsString("\n    ", $json);
        $this->assertSame(1, substr_count($page->html(), 'id="log-details-json"'));
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $page->html());
        $this->actingAs(User::factory()->create());
        $this->get(LogMessageResource::getUrl('view', ['record' => $record->id]))->assertForbidden();
    }

    public function test_audit_limits_are_configurable_and_multiple_log_processors_keep_sanitized_details(): void
    {
        config(['diagnostics.audit_max_value_length' => 12, 'diagnostics.audit_max_items' => 4]);
        $details = new AuditDetails(['name' => str_repeat('x', 30), 'rows' => range(1, 8), 'changes' => []]);
        $record = new LogRecord(new \DateTimeImmutable, 'audit', Level::Info, 'Audit test', ['audit' => $details]);
        $redactor = new RedactSensitiveData;
        $twice = $redactor($redactor($record));
        $data = json_decode(json_encode($twice->context, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)['audit'];
        $this->assertSame(str_repeat('x', 12).'… [skrócono]', $data['name']);
        $this->assertSame(4, $data['rows']['_omitted_items']);
        $this->assertSame('[e-mail ukryty]', $redactor->text('private@example.test'));
    }

    public function test_stateful_api_authentication_and_bearer_keys_have_safe_actor_metadata(): void
    {
        $this->administrator->withAccessToken(new \Laravel\Sanctum\TransientToken);
        $user = User::factory()->create();
        $this->assertNull(data_get($this->entries('User', $user->id)->last()->context, 'audit.source.access_id'));
        $token = $this->administrator->createToken('Audit API', ['user:read']);
        $this->administrator->withAccessToken($token->accessToken);
        $user->update(['name' => 'Updated through API']);
        $this->assertSame($token->accessToken->id, data_get($this->entries('User', $user->id)->last()->context, 'audit.source.access_id'));
    }

    public function test_legacy_audit_entries_still_render_and_explain_their_missing_snapshots(): void
    {
        $record = LogMessage::create(['level' => 200, 'level_name' => 'INFO', 'message' => 'Old audit', 'logged_at' => now(),
            'context' => ['event' => 'model.updated', 'changed_fields' => ['settings']], 'extra' => []]);
        Livewire::test(LogMessageResource\Pages\ViewLogMessage::class, ['record' => $record->id])
            ->assertSee(__('This older entry contains only the data recorded at the time. Values before and after the operation are available for new audit entries.'));
    }

    public function test_form_type_normalization_does_not_report_an_unchanged_field_as_modified(): void
    {
        $product = Product::factory()->create(['only_official' => true])->fresh();
        $product->update(['title' => 'Changed title', 'only_official' => '1']);
        $changes = $this->entries('Product', $product->id)->last()->context['audit']['changes'];
        $this->assertArrayHasKey('title', $changes);
        $this->assertArrayNotHasKey('only_official', $changes);
    }
}
