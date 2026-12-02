<?php

// Isolated SMTP endpoint used by SmtpCertificateTest; it never relays messages.
[$script, $certificate, $key, $mode, $resultFile] = $argv;
$context = stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    throw new RuntimeException($error, $errno);
}
echo stream_socket_get_name($server, false).PHP_EOL;
flush();
$socket = stream_socket_accept($server, 15);
$commands = [];
if ($socket !== false) {
    stream_set_timeout($socket, 5);
    if ($mode !== 'implicit' || @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        fwrite($socket, "220 smtp.example.test ready\r\n");
        while (($line = @fgets($socket)) !== false) {
            $commands[] = trim($line);
            if (str_starts_with($line, 'EHLO')) {
                fwrite($socket, $mode === 'plaintext' ? "250 smtp.example.test\r\n" : "250-smtp.example.test\r\n250 STARTTLS\r\n");
            } elseif (str_starts_with($line, 'STARTTLS')) {
                fwrite($socket, "220 Start TLS\r\n");
                if (! @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                    break;
                }
            } elseif (str_starts_with($line, 'QUIT')) {
                fwrite($socket, "221 Bye\r\n");
                break;
            } else {
                fwrite($socket, "500 Not supported\r\n");
            }
        }
    }
    fclose($socket);
}
while ($error = openssl_error_string()) {
    fwrite(STDERR, $error.PHP_EOL);
}
file_put_contents($resultFile, json_encode($commands, JSON_THROW_ON_ERROR));
fclose($server);
