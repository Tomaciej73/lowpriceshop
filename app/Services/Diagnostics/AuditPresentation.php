<?php

namespace App\Services\Diagnostics;

use Yoeriboven\LaravelLogDb\Models\LogMessage;

class AuditPresentation
{
    public function details(LogMessage $record): array
    {
        $context = $record->context ?? [];
        $event = is_string($context['event'] ?? null) ? $context['event'] : '';
        $audit = is_array($context['audit'] ?? null) ? $context['audit'] : [];
        if ($audit === []) {
            [$action, $description, $status] = app(AuditEvent::class)->definition($event);
            $audit = ['operation' => $action, 'actor' => ['id' => $context['actor_id'] ?? null],
                'intent' => ['action' => $action, 'description' => $description],
                'result' => ['status' => $status, 'description' => $record->message, 'reason' => $context['reason'] ?? null]];
            if ($event === 'auth.failed') {
                // Older Failed listeners incorrectly used the target account as actor.
                $audit['subject'] = $audit['actor'];
                $audit['actor'] = ['type' => 'guest', 'id' => null, 'authenticated' => false];
            }
            $audit['presentation_only'] = true;
        }
        foreach (['actor', 'subject'] as $kind) {
            if (! is_array($audit[$kind] ?? null)) {
                continue;
            }
            $person = $audit[$kind];
            $missing = array_diff(['name', 'full_name', 'email', 'phone'], array_keys($person));
            if ($missing === [] || empty($person['id'])) {
                continue;
            }
            $profile = app(AuditIdentity::class)->storedProfile($person['id']);
            if ($profile !== null) {
                $audit[$kind] = [...$profile, ...$person, 'identity_source' => 'partly_current_profile',
                    'current_profile_fields' => array_values(array_diff(array_keys($profile), array_keys($person), ['authenticated', 'identity_source']))];
                if (! array_key_exists('authenticated', $person)) {
                    $audit[$kind]['authenticated'] = $kind === 'actor' && in_array($event, ['auth.login', 'auth.logout'], true) ? true : null;
                }
            } else {
                $audit[$kind] = [...$person, 'identity_source' => 'unavailable'];
            }
        }
        return $audit;
    }

    public function usesCurrentProfile(array $audit): bool
    {
        return in_array('partly_current_profile', [data_get($audit, 'actor.identity_source'), data_get($audit, 'subject.identity_source')], true);
    }

    public function statusLabel(?string $status): string
    {
        return match ($status) {
            'succeeded' => __('Completed successfully'), 'failed' => __('Failed'), 'rejected' => __('Rejected'),
            'blocked' => __('Blocked'), 'running' => __('In progress'), 'queued' => __('Queued'),
            'retrying' => __('Awaiting retry'), 'pending_verification' => __('Awaiting confirmation'),
            'skipped' => __('Skipped'), 'cancelled' => __('Cancelled'), default => __('Recorded; outcome not specified'),
            'received' => __('Request received'),
        };
    }

    public function identityLabel(array $person): string
    {
        return $person['full_name'] ?? $person['name'] ?? match ($person['type'] ?? null) {
            'system' => __('System'), 'guest' => __('Unidentified visitor'), default => __('Identity not recorded'),
        };
    }
}
