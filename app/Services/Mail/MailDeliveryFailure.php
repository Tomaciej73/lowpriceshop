<?php

namespace App\Services\Mail;

use Throwable;

class MailDeliveryFailure
{
    /** SMTP debug transcripts can contain credentials and entire messages. Only emit known reasons. */
    public static function describe(Throwable $error): array
    {
        $text = mb_strtolower($error->getMessage());
        $code = match (true) {
            $error instanceof MailConfigurationException => $error->reason,
            str_contains($text, 'nie potwierdził wysyłki') => 'mail_not_sent',
            str_contains($text, 'authenticat'), preg_match('/\b53[04578]\b/', $text) === 1 => 'smtp_authentication',
            str_contains($text, 'certificate'), str_contains($text, 'peer name'), str_contains($text, 'cafile'), str_contains($text, 'certyfikat') => 'smtp_certificate',
            str_contains($text, 'starttls'), str_contains($text, 'tls is required') => 'smtp_tls_required',
            str_contains($text, 'getaddrinfo'), str_contains($text, 'name or service not known'), str_contains($text, 'could not resolve') => 'smtp_dns',
            str_contains($text, 'timed out'), str_contains($text, 'timeout') => 'smtp_timeout',
            str_contains($text, 'refused'), str_contains($text, 'unreachable'), str_contains($text, 'no route to host') => 'smtp_connection',
            preg_match('/\b(?:550|551|553|554)\b/', $text) === 1 => 'smtp_rejected',
            default => 'mail_delivery_error',
        };

        $details = app(\App\Logging\RedactSensitiveData::class)->text(mb_scrub($error->getMessage(), 'UTF-8'));
        if (preg_match('/Content-Type:|Content-Transfer-Encoding:|-----BEGIN /i', $details)) {
            $details = self::reason($code);
        }
        return ['error_code' => $code, 'error_type' => $error::class, 'reason' => self::reason($code), 'details' => mb_substr(preg_replace('/\s+/u', ' ', $details), 0, 700)];
    }

    public static function reason(string $code): string
    {
        return match ($code) {
            'mail_disabled' => 'Wysyłka poczty jest wyłączona. Ustaw MAIL_MAILER=smtp i sprawdź konfigurację SMTP.',
            'smtp_host_missing' => 'Nie ustawiono serwera SMTP. Uzupełnij MAIL_HOST.',
            'mail_sender_missing' => 'Nie ustawiono adresu nadawcy. Uzupełnij MAIL_FROM_ADDRESS.',
            'mail_not_sent' => 'Transport pocztowy nie potwierdził wysyłki. Wiadomość nie została oznaczona jako wysłana.',
            'smtp_authentication' => 'Serwer SMTP odrzucił uwierzytelnianie. Sprawdź login, hasło i uprawnienia konta pocztowego.',
            'smtp_certificate' => 'Nie udało się zweryfikować certyfikatu SMTP. Sprawdź zaufany CA, nazwę serwera i ważność certyfikatu.',
            'smtp_tls_required' => 'Serwer SMTP nie nawiązał wymaganego połączenia TLS. Sprawdź port i tryb STARTTLS lub SMTPS.',
            'smtp_dns' => 'Kontener nie może rozwiązać nazwy serwera SMTP. Sprawdź DNS i nazwę hosta.',
            'smtp_timeout' => 'Przekroczono czas oczekiwania na serwer SMTP. Sprawdź sieć, zaporę i dostępność serwera.',
            'smtp_connection' => 'Nie można połączyć się z serwerem SMTP. Sprawdź adres, port i zaporę sieciową.',
            'smtp_rejected' => 'Serwer SMTP odrzucił wiadomość. Sprawdź nadawcę, odbiorcę i zasady przekazywania poczty.',
            default => 'Wysyłka wiadomości nie powiodła się. Sprawdź konfigurację poczty i dostępność serwera.',
        };
    }
}
