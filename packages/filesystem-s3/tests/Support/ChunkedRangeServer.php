<?php

declare(strict_types=1);

/**
 * A one-request HTTP server for the S3 streaming test, run as a child process.
 *
 * It answers the first request with a chunked 206 for bytes 100-149 of a file of
 * 200,000 bytes, sends the first 20 bytes, then holds back the last chunk until
 * the parent writes a line to its standard input. Output, one line each:
 * "PORT <port>" once it listens and "STATUS released|timeout|no-request" at the end.
 * Every wait is limited to 30 seconds, so a test cannot hang.
 */
const WAIT_SECONDS = 30;

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

if ($server === false) {
    fwrite(STDERR, "Cannot listen: $errorMessage ($errorCode)\n");

    exit(1);
}

fwrite(STDOUT, 'PORT ' . parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT) . "\n");

$connection = stream_socket_accept($server, WAIT_SECONDS);

if ($connection === false) {
    fwrite(STDOUT, "STATUS no-request\n");

    exit(1);
}

stream_set_timeout($connection, WAIT_SECONDS);

while (
    ($line = fgets($connection)) !== false
    && trim($line) !== ''
) {
    // Skip the request line and headers
}

$first = 'abcdefghijklmnopqrst';
$last = '012345678901234567890123456789';

fwrite(
    $connection,
    "HTTP/1.1 206 Partial Content\r\n"
    . "Content-Type: application/octet-stream\r\n"
    . "Content-Range: bytes 100-149/200000\r\n"
    . "Transfer-Encoding: chunked\r\n"
    . "Connection: close\r\n\r\n"
    . dechex(strlen($first)) . "\r\n" . $first . "\r\n",
);

$readable = [STDIN];
$write = null;
$except = null;
$released = stream_select($readable, $write, $except, WAIT_SECONDS) === 1
    && fgets(STDIN) !== false;

fwrite($connection, dechex(strlen($last)) . "\r\n" . $last . "\r\n0\r\n\r\n");
fclose($connection);

fwrite(STDOUT, 'STATUS ' . ($released ? 'released' : 'timeout') . "\n");
