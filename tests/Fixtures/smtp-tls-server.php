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
$authenticated = false;
$mailMode = in_array($mode, ['deliver', 'reject_sender'], true);
if ($socket !== false) {
    stream_set_timeout($socket, 5);
    if ($mode !== 'implicit' || @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        fwrite($socket, "220 smtp.example.test ready\r\n");
        while (($line = @fgets($socket)) !== false) {
            $commands[] = str_starts_with($line, 'AUTH ') ? 'AUTH PLAIN [test credentials omitted]' : trim($line);
            if (str_starts_with($line, 'EHLO')) {
                fwrite($socket, $mode === 'plaintext' ? "250 smtp.example.test\r\n" : ($mailMode ? "250-smtp.example.test\r\n250-STARTTLS\r\n250 AUTH PLAIN\r\n" : "250-smtp.example.test\r\n250 STARTTLS\r\n"));
            } elseif (str_starts_with($line, 'STARTTLS')) {
                fwrite($socket, "220 Start TLS\r\n");
                if (! @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                    break;
                }
            } elseif ($mailMode && str_starts_with($line, 'AUTH PLAIN')) {
                $authenticated = true;
                fwrite($socket, "235 2.7.0 Authentication successful\r\n");
            } elseif ($mailMode && str_starts_with($line, 'MAIL FROM:')) {
                fwrite($socket, ! $authenticated ? "530 5.7.0 Authentication required\r\n"
                    : ($mode === 'reject_sender' ? "550 5.7.1 Sender not authorized\r\n" : "250 2.1.0 Sender accepted\r\n"));
            } elseif ($mailMode && str_starts_with($line, 'RCPT TO:')) {
                fwrite($socket, "250 2.1.5 Recipient accepted\r\n");
            } elseif ($mailMode && trim($line) === 'DATA') {
                fwrite($socket, "354 End data with a dot\r\n");
                $bytes = 0;
                while (($data = @fgets($socket)) !== false && $data !== ".\r\n") { $bytes += strlen($data); }
                $commands[] = 'MESSAGE_BYTES '.$bytes;
                fwrite($socket, "250 2.0.0 Queued by local test fixture\r\n");
            } elseif ($mailMode && str_starts_with($line, 'RSET')) {
                fwrite($socket, "250 Reset\r\n");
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
