<?php

namespace App\Services\Mail;

use Illuminate\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;

class SmtpTransportFactory
{
    public function configuration(): array
    {
        return (new ConfigurationUrlParser)->parseConfiguration(config('mail.mailers.smtp'));
    }

    public function create(array $config): EsmtpTransport
    {
        self::assertCredentialsComplete($config);
        $transport = (new EsmtpTransportFactory)->create(new Dsn(
            ($config['scheme'] ?? null) ?: ($config['port'] == 465 ? 'smtps' : 'smtp'),
            $config['host'],
            $config['username'] ?? null,
            $config['password'] ?? null,
            (int) $config['port'],
            $config,
        ));

        $stream = $transport->getStream();
        $stream->setStreamOptions(array_replace_recursive($stream->getStreamOptions(), $this->streamOptions($config)));
        if (isset($config['timeout'])) {
            $stream->setTimeout((float) $config['timeout']);
        }

        return $transport;
    }

    public static function assertCredentialsComplete(array $config): void
    {
        if (blank($config['username'] ?? null) && filled($config['password'] ?? null)) {
            throw new MailConfigurationException('smtp_username_missing');
        }
        if (filled($config['username'] ?? null) && blank($config['password'] ?? null)) {
            throw new MailConfigurationException('smtp_password_missing');
        }
    }

    public function streamOptions(array $config): array
    {
        $ssl = [
            'verify_peer' => (bool) ($config['verify_peer'] ?? true),
            'verify_peer_name' => (bool) ($config['verify_peer'] ?? true),
            'allow_self_signed' => false,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            'peer_name' => filled($config['peer_name'] ?? null) ? $config['peer_name'] : trim($config['host'], '[]'),
            'SNI_enabled' => true,
        ];

        if (filled($config['ca_file'] ?? null)) {
            $path = $config['ca_file'];
            if (! preg_match('~^(?:[A-Za-z]:[\\\\/]|[\\\\/])~', $path)) {
                $path = base_path($path);
            }
            if (! is_file($path) || ! is_readable($path)) {
                throw new InvalidArgumentException('Plik zaufanych certyfikatów SMTP nie istnieje lub nie można go odczytać.');
            }
            $ssl['cafile'] = $path;
        }

        return ['ssl' => $ssl];
    }
}
