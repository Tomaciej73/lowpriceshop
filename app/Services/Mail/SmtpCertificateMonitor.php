<?php

namespace App\Services\Mail;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class SmtpCertificateMonitor
{
    public function __construct(protected SmtpTransportFactory $factory) {}

    /**
     * Verify the same TLS identity as the mail transport, without authenticating or sending mail.
     */
    public function check(): array
    {
        $config = $this->factory->configuration();
        $host = trim((string) ($config['host'] ?? ''), '[]');
        $port = filter_var($config['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $timeout = (float) ($config['timeout'] ?? 0);
        if ($host === '' || ! $port || $timeout <= 0) {
            throw new InvalidArgumentException('Uzupełnij nazwę serwera, port i limit czasu połączenia SMTP.');
        }
        if (! ($config['verify_peer'] ?? true)) {
            throw new InvalidArgumentException('Kontrola certyfikatu SMTP wymaga włączonej weryfikacji TLS.');
        }

        $options = $this->factory->streamOptions($config);
        $options['ssl']['capture_peer_cert'] = true;
        $context = stream_context_create($options);
        $address = str_contains($host, ':') ? '['.$host.']' : $host;
        $deadline = microtime(true) + $timeout;
        $socket = @stream_socket_client('tcp://'.$address.':'.$port, $errorCode, $errorMessage, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new RuntimeException('Nie można połączyć się z serwerem SMTP: '.$errorMessage, $errorCode);
        }

        try {
            $scheme = ($config['scheme'] ?? null) ?: ($port === 465 ? 'smtps' : 'smtp');
            if (! in_array($scheme, ['smtp', 'smtps'], true)) {
                throw new InvalidArgumentException('Nieobsługiwany tryb połączenia SMTP.');
            }
            if ($scheme === 'smtps') {
                $this->enableTls($socket, $deadline);
            }

            $this->readResponse($socket, 220, $deadline);
            $domain = ($config['local_domain'] ?? null) ?: gethostname();
            if (! is_string($domain) || $domain === '' || preg_match('/[\r\n]/', $domain)) {
                throw new InvalidArgumentException('Nieprawidłowa nazwa klienta EHLO w konfiguracji SMTP.');
            }
            $this->write($socket, 'EHLO '.$domain."\r\n", $deadline);
            $response = $this->readResponse($socket, 250, $deadline);

            if ($scheme === 'smtp') {
                if (! preg_match('/^250[ -]STARTTLS(?:\s|$)/mi', $response)) {
                    throw new RuntimeException('Serwer SMTP nie udostępnia STARTTLS.');
                }
                $this->write($socket, "STARTTLS\r\n", $deadline);
                $this->readResponse($socket, 220, $deadline);
                $this->enableTls($socket, $deadline);
                $this->write($socket, 'EHLO '.$domain."\r\n", $deadline);
                $this->readResponse($socket, 250, $deadline);
            }

            $certificate = stream_context_get_options($socket)['ssl']['peer_certificate'] ?? null;
            if ($certificate === null || ! openssl_x509_export($certificate, $pem)) {
                throw new RuntimeException('Serwer SMTP nie przekazał poprawnego certyfikatu.');
            }
            $parsed = openssl_x509_parse($certificate);
            if (! isset($parsed['validTo_time_t'])) {
                throw new RuntimeException('Nie można odczytać daty ważności certyfikatu SMTP.');
            }
            $this->write($socket, "QUIT\r\n", $deadline);

            $path = (string) config('mail.tls_check.certificate_path');
            if ($path === '' || preg_match('~(?:^|[\\\\/])\.\.(?:[\\\\/]|$)|^(?:[A-Za-z]:|[\\\\/])~', $path)) {
                throw new InvalidArgumentException('Ustaw względną ścieżkę zapisu certyfikatu SMTP w prywatnym magazynie plików.');
            }
            $destination = Storage::disk('local')->path($path);
            $changed = ! File::isFile($destination) || File::get($destination) !== $pem;
            $result = [
                'checked_at' => now()->toIso8601String(),
                'host' => $host,
                'port' => $port,
                'peer_name' => $options['ssl']['peer_name'],
                'expires_at' => gmdate(DATE_ATOM, $parsed['validTo_time_t']),
                'days_remaining' => (int) floor(($parsed['validTo_time_t'] - time()) / 86400),
                'changed' => $changed,
                'protocol' => stream_get_meta_data($socket)['crypto']['protocol'] ?? null,
            ];
            File::ensureDirectoryExists(dirname($destination));
            // This is a verified server certificate snapshot; it never replaces the trusted CA file.
            File::replace($destination, $pem);
            File::replace($destination.'.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return $result;
        } finally {
            fclose($socket);
        }
    }

    protected function setTimeout($socket, float $deadline): void
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('Przekroczono limit czasu kontroli SMTP.');
        }
        stream_set_timeout($socket, (int) $remaining, (int) (($remaining - (int) $remaining) * 1000000));
    }

    protected function enableTls($socket, float $deadline): void
    {
        $this->setTimeout($socket, $deadline);
        if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
            throw new RuntimeException('Nie udało się zweryfikować TLS serwera SMTP. Sprawdź zaufany certyfikat CA, nazwę serwera i ważność certyfikatu.');
        }
    }

    protected function write($socket, string $command, float $deadline): void
    {
        while ($command !== '') {
            $this->setTimeout($socket, $deadline);
            $written = @fwrite($socket, $command);
            if (! $written) {
                throw new RuntimeException('Nie można wysłać polecenia kontroli SMTP.');
            }
            $command = substr($command, $written);
        }
    }

    protected function readResponse($socket, int $expected, float $deadline): string
    {
        $response = '';
        for ($count = 0; $count < 100; $count++) {
            $this->setTimeout($socket, $deadline);
            $line = @fgets($socket, 1024);
            if (! is_string($line) || ! preg_match('/^(\d{3})([ -])/', $line, $matches)) {
                throw new RuntimeException('Brak poprawnej odpowiedzi serwera SMTP lub przekroczony limit czasu.');
            }
            if ((int) $matches[1] !== $expected) {
                throw new RuntimeException('Nieoczekiwany kod odpowiedzi SMTP: '.$matches[1].'.');
            }
            $response .= $line;
            if ($matches[2] === ' ') {
                return $response;
            }
        }
        throw new RuntimeException('Odpowiedź serwera SMTP przekroczyła dopuszczalną długość.');
    }
}
