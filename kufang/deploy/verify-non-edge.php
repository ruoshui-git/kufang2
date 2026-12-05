<?php

function sendRequest(string $headers, string $body = '')
{
    $peer = stream_socket_client('tcp://web:8320', timeout: 5);
    stream_set_timeout($peer, 8);
    fwrite($peer, $headers.$body);

    return $peer;
}

function expectResponse($peer, int $status, string $code): void
{
    $response = stream_get_contents($peer);
    fclose($peer);
    if (! str_starts_with($response, "HTTP/1.1 $status ") || ! str_contains($response, '"code":"'.$code.'"')) {
        throw new RuntimeException("Expected HTTP $status $code");
    }
}

$host = getenv('KUFANG_FIXTURE_HOST');
$headers = "Host: $host\r\nOrigin: https://$host\r\nConnection: close\r\n";
$body = '{"login":"non-edge-fixture","password":"synthetic-invalid-password"}';
$peer = sendRequest(
    "POST /api/v1/session HTTP/1.1\r\n".$headers
    ."X-Forwarded-Proto: https\r\nX-Forwarded-For: 203.0.113.17\r\n"
    ."Forwarded: for=203.0.113.17;proto=https\r\nContent-Type: application/json\r\n"
    .'Content-Length: '.strlen($body)."\r\n\r\n",
    $body,
);
expectResponse($peer, 403, 'CSRF');

$upload = "POST /api/v1/uploads HTTP/1.1\r\n".$headers."Content-Type: image/png\r\nContent-Length: 64\r\n";
$held = sendRequest($upload."X-Forwarded-For: 203.0.113.17\r\n\r\n");
usleep(200_000);
$attempt = sendRequest($upload."X-Forwarded-For: 198.51.100.17\r\n\r\n", str_repeat('x', 64));
expectResponse($attempt, 503, 'RETRYABLE');
fwrite($held, str_repeat('x', 64));
expectResponse($held, 415, 'UNSUPPORTED_MEDIA');
