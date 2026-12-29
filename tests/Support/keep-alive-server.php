<?php

declare(strict_types=1);

/**
 * A local server that answers every request with the number of the connection it arrived on.
 *
 * Run as its own process by `MigrationApiClientTest`. Prints the port it listens on, keeps each
 * connection open between requests, and exits when no request has come for ten seconds.
 */
$server = stream_socket_server('tcp://127.0.0.1:0');

if ($server === false) {
    exit(1);
}

echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";

$open = [];
$opened = 0;

while (true) {
    // Number 0 is the server itself; the connections are numbered from 1
    $ready = [$server] + $open;
    $write = null;
    $except = null;

    // Nothing asked for ten seconds, so the test is over
    if (stream_select($ready, $write, $except, 10) < 1) {
        exit(0);
    }

    foreach ($ready as $number => $stream) {
        // A new connection gets the next number
        if ($stream === $server) {
            $connection = stream_socket_accept($server);

            if ($connection !== false) {
                $open[++$opened] = $connection;
            }

            continue;
        }

        $line = fgets($stream);

        // The other end closed the connection
        if ($line === false) {
            fclose($stream);
            unset($open[$number]);

            continue;
        }

        // Read the rest of the request's headers; a GET has no body
        while ($line !== false && trim($line) !== '') {
            $line = fgets($stream);
        }

        $body = json_encode(['connection' => $number]);
        fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen((string) $body)."\r\n\r\n".$body);
    }
}
