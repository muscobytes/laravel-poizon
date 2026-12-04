<?php

$context = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'local_pk' => $argv[2]]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    exit(1);
}
echo stream_socket_get_name($server, false).PHP_EOL;
fflush(STDOUT);

$client = @stream_socket_accept($server, 4);
if ($client === false) {
    echo 'no connection'.PHP_EOL;
    exit(0);
}
stream_set_timeout($client, 4);
if (stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
    exit(1);
}
echo 'tls ready'.PHP_EOL;
fflush(STDOUT);

$wire = (string) @fgets($client);
if ($wire !== '') {
    $length = 0;
    while (($line = fgets($client)) !== false) {
        $wire .= $line;
        if ($line === "\r\n") {
            break;
        }
        if (preg_match('/^Content-Length: (\d+)/i', $line, $matches)) {
            $length = (int) $matches[1];
        }
    }
    if ($length > 0) {
        $wire .= stream_get_contents($client, $length);
    }
    $body = '{"code":200}';
    fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
}
echo json_encode($wire, JSON_THROW_ON_ERROR).PHP_EOL;
