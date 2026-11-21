<?php
declare(strict_types=1);

/**
 * A tiny single-process HTTP server for the IMP-8 tests and the manual speed script:
 *
 *   php edit/tests/fixtures/wp_server.php PORT [DELAY_MS=100] [OPTIONS_JSON]
 *
 * It serves fake_wordpress() on 127.0.0.1:PORT and answers every request after
 * DELAY_MS without blocking the others (non-blocking sockets plus a timer), so
 * concurrent requests overlap like a real network would. HTTP/1.0 style: one
 * response per connection. Test use only.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/fake_wordpress.php';

$port = (int) ($argv[1] ?? 0);
$delay = (int) ($argv[2] ?? 100) / 1000;
$options = (array) json_decode((string) ($argv[3] ?? '{}'), true);
$host = '127.0.0.1:' . $port;
$wp = \WYSiteIWYG\Tests\fake_wordpress(['host' => $host] + $options);

$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
if ($server === false) {
    fwrite(STDERR, "cannot listen: $error\n");
    exit(1);
}

$respond = static function (string $request) use ($wp, $host): string {
    $line = strtok($request, "\r\n");
    $uri = (string) (explode(' ', (string) $line)[1] ?? '/');
    if (str_starts_with($uri, '/__redirect-private')) {
        return "HTTP/1.1 302 Found\r\nLocation: http://10.0.0.1/secret.png\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
    }
    $route = $wp['routes'][$host . $uri] ?? $wp['routes'][$host . strtok($uri, '?')] ?? null;
    if (!is_array($route) && !str_ends_with((string) parse_url($uri, PHP_URL_PATH), '/')) {
        $route = $wp['routes'][$host . $uri . '/'] ?? null;
    }
    if (!is_array($route)) {
        return "HTTP/1.1 404 Not Found\r\nContent-Type: text/plain\r\nContent-Length: 9\r\nConnection: close\r\n\r\nnot found";
    }
    // The fixture links with https://; this server speaks http.
    $body = str_replace('https://' . $host, 'http://' . $host, (string) $route[1]);

    return "HTTP/1.1 200 OK\r\nContent-Type: " . $route[0] . "\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
};

$clients = []; // id => ['socket', 'buffer', 'due' => float|null]
while (true) {
    $read = [$server];
    foreach ($clients as $client) {
        if ($client['due'] === null) {
            $read[] = $client['socket'];
        }
    }
    $write = $except = null;
    $next = null;
    foreach ($clients as $client) {
        if ($client['due'] !== null) {
            $next = $next === null ? $client['due'] : min($next, $client['due']);
        }
    }
    $wait = $next === null ? 1.0 : max(0.0, $next - microtime(true));
    if (@stream_select($read, $write, $except, (int) $wait, (int) (($wait - (int) $wait) * 1000000)) !== false) {
        foreach ($read as $socket) {
            if ($socket === $server) {
                if (($conn = @stream_socket_accept($server, 0)) !== false) {
                    stream_set_blocking($conn, false);
                    $clients[(int) $conn] = ['socket' => $conn, 'buffer' => '', 'due' => null];
                }
                continue;
            }
            $id = (int) $socket;
            $data = fread($socket, 65536);
            if ($data === '' || $data === false) {
                if (feof($socket)) {
                    fclose($socket);
                    unset($clients[$id]);
                }
                continue;
            }
            $clients[$id]['buffer'] .= $data;
            if (str_contains($clients[$id]['buffer'], "\r\n\r\n")) {
                $clients[$id]['due'] = microtime(true) + $delay;
            }
        }
    }
    foreach ($clients as $id => $client) {
        if ($client['due'] !== null && $client['due'] <= microtime(true)) {
            stream_set_blocking($client['socket'], true);
            fwrite($client['socket'], $respond($client['buffer']));
            fclose($client['socket']);
            unset($clients[$id]);
        }
    }
}
