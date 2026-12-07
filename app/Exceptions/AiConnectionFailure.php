<?php

namespace App\Exceptions;

use App\Services\Ai\SecretRedactor;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use RuntimeException;
use Throwable;

final class AiConnectionFailure extends RuntimeException
{
    private const array PROVIDER_ERRORS = [
        'access_denied', 'invalid_grant', 'invalid_client', 'invalid_request', 'unauthorized_client', 'invalid_scope',
        'temporarily_unavailable', 'server_error', 'user_profile_already_linked', 'user_profile_not_billable',
        'user_profile_billing_not_authorized', 'linked_organization_spend_limit_reached', 'linked_organization_billing_unavailable',
        'enforced_spend_limit_reached', 'billing_error', 'payment_required', 'insufficient_quota', 'quota_exceeded',
        'invalid_api_key', 'authentication_error', 'permission_error', 'not_found_error', 'model_not_found',
        'rate_limit_error', 'rate_limit_exceeded', 'overloaded_error', 'api_error', 'subscription_sharing_usage_limit_exceeded',
        'subscription_sharing_unsupported_capability', 'subscription_sharing_user_not_eligible', 'subscription_sharing_usage_unavailable',
        'unauthenticated', 'permission_denied', 'resource_exhausted', 'not_found', 'invalid_argument', 'unavailable',
        'failed_precondition', 'deadline_exceeded', 'internal', 'api_key_invalid', 'service_disabled', 'billing_disabled',
    ];

    public function __construct(
        public readonly string $stage,
        public readonly string $reason,
        public readonly ?int $status = null,
        public readonly ?string $providerError = null,
        public readonly ?string $vendorRequestId = null,
        public readonly ?string $exceptionType = null,
    ) {
        parent::__construct($reason);
    }

    public static function requireSuccess(Response $response, string $stage): void
    {
        if (! $response->successful()) {
            throw self::response($response, $stage);
        }
    }

    public static function send(string $stage, Closure $request): Response
    {
        try {
            return $request();
        } catch (Throwable $failure) {
            throw self::from($failure, $stage);
        }
    }

    public static function response(Response $response, string $stage): self
    {
        return self::http($stage, $response->status(), $response->json(), $response->header('request-id') ?: $response->header('x-request-id'));
    }

    public static function http(string $stage, int $status, mixed $payload, ?string $requestId = null): self
    {
        $error = null;
        foreach (['error.details.error_code', 'error.details.0.reason', 'error.code', 'error.status', 'error.type', 'error'] as $path) {
            if (($error = self::knownError(data_get($payload, $path))) !== null) {
                break;
            }
        }
        $reason = match (true) {
            $error === 'invalid_grant' => 'reconnect',
            $error === 'invalid_scope' => 'consent',
            $stage === 'web_search' && in_array($error, ['subscription_sharing_unsupported_capability', 'subscription_sharing_user_not_eligible'], true) => 'web_search_unavailable',
            in_array($error, ['invalid_client', 'unauthorized_client', 'service_disabled'], true) => 'configuration',
            in_array($error, ['insufficient_quota', 'quota_exceeded', 'billing_error', 'billing_disabled',
                'payment_required', 'user_profile_not_billable', 'linked_organization_billing_unavailable',
                'linked_organization_spend_limit_reached', 'enforced_spend_limit_reached'], true), $status === 402 => 'billing',
            $status === 401, $status === 403, in_array($error, ['api_key_invalid', 'invalid_api_key', 'authentication_error'], true) => 'access',
            $error === 'model_not_found', $status === 404 && in_array($stage, ['model_list', 'model_test', 'inference'], true) => 'model_unavailable',
            $status === 408, $status === 504 => 'timeout',
            $status === 429 => 'limit',
            $status >= 500 => 'unavailable',
            default => 'rejected',
        };

        return new self($stage, $reason, $status, $error, self::safeRequestId($requestId));
    }

    public static function safeRequestId(?string $requestId): ?string
    {
        return $requestId !== null && preg_match('/\A(?:req[_-]|[a-fA-F0-9]{8}-)[a-zA-Z0-9_-]{1,100}\z/', $requestId) === 1
            ? $requestId : null;
    }

    public static function knownError(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower($value);
        $index = array_search($normalized, self::PROVIDER_ERRORS, true);

        return $index === false ? null : self::PROVIDER_ERRORS[$index];
    }

    public static function from(Throwable $failure, string $stage): self
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof self) {
                return $cause;
            }
            if ($cause instanceof RequestException) {
                return self::response($cause->response, $stage);
            }
        }

        $reason = match (true) {
            $failure instanceof InvalidApiKeyException => 'access',
            $failure instanceof InsufficientCreditsException => 'billing',
            $failure instanceof RateLimitedException => 'limit',
            $failure instanceof ProviderOverloadedException => 'unavailable',
            $failure instanceof ConnectionException, $failure instanceof ProviderConnectionException => preg_match('/timed out|timeout|cURL error 28/i', $failure->getMessage()) ? 'timeout' : 'network',
            default => 'unexpected',
        };

        return new self($stage, $reason, exceptionType: $failure::class);
    }

    public function feedback(string $mode): string
    {
        return match ($this->reason) {
            'access' => $mode === 'api_key' || $mode === 'server'
                ? __('The provider refused access. Check the API key and its permissions.')
                : __('The provider refused access. Check the account permissions or connect again.'),
            'billing' => __('The provider reached a spending limit or requires an active billing account.'),
            'limit' => __('The provider limit was reached. Try again after it resets.'),
            'model_unavailable' => __('The selected model is unavailable. Choose a model you have access to.'),
            'no_models' => __('The provider returned no supported models for this connection.'),
            'configuration' => __('Check the saved provider settings and the permissions granted by the provider.'),
            'consent' => __('The provider did not grant the required permissions. Start the connection again and confirm access.'),
            'cancelled' => __('Sign-in was cancelled. You can try connecting again.'),
            'session', 'reconnect' => __('The authorization is no longer valid. Connect your account again.'),
            'changed' => __('This connection changed while the request was running. Refresh the page and try again.'),
            'timeout' => __('The provider took too long to respond. Try again in a moment.'),
            'network', 'unavailable' => __('The provider is currently unreachable. Try again in a moment.'),
            'invalid_response' => __('The model did not return a usable response. Check whether it supports this task.'),
            'web_search_unavailable' => __('Web search is unavailable for this ChatGPT model or account. Choose a model with web search and test again.'),
            'rejected' => __('The provider rejected the request. Check the selected model and connection settings.'),
            default => __('The AI operation could not be completed. Try again in a moment.'),
        };
    }

    public function writeLog(string $provider, string $mode, ?string $model = null, ?int $actorId = null, ?string $secret = null): void
    {
        $model = filled($model) ? SecretRedactor::redact((string) $model, $secret) : null;
        $model = $model !== null && preg_match('/\A[a-zA-Z0-9._:\/-]{1,120}\z/', $model) ? $model : null;
        $details = array_filter([
            'dostawca='.$provider,
            'tryb='.$mode,
            'etap='.$this->stage,
            'przyczyna='.$this->reason,
            $this->status === null ? null : 'HTTP '.$this->status,
            $this->providerError,
            $this->vendorRequestId === null ? null : 'żądanie dostawcy '.$this->vendorRequestId,
            $model === null ? null : 'model '.$model,
            $actorId === null ? null : 'konto #'.$actorId,
            $this->exceptionType === null ? null : class_basename($this->exceptionType),
        ]);

        Log::warning('Operacja AI nie powiodła się ('.implode(', ', $details).').', array_filter([
            'event' => 'ai.connection_failed',
            'provider' => $provider,
            'mode' => $mode,
            'stage' => $this->stage,
            'reason' => $this->reason,
            'http_status' => $this->status,
            'provider_error' => $this->providerError,
            'vendor_request_id' => $this->vendorRequestId,
            'model' => $model,
            'actor_id' => $actorId,
            'exception' => $this->exceptionType,
        ], fn ($value): bool => $value !== null));
    }
}
