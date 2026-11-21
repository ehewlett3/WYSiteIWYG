<?php
declare(strict_types=1);

namespace WYSiteIWYG\Tests;

/**
 * Start / stop the fixture server in wp_server.php (a PHP built-in server on
 * 127.0.0.1) and allow that one port through the test-only SSRF seam.
 *
 * @param array<string, mixed> $options fake_wordpress() options
 * @return array{process:resource, port:int, url:string}|null null when no server could be started
 */
function start_fixture_server(array $options = [], int $delayMs = 0): ?array
{
    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($probe === false) {
        return null;
    }
    $port = (int) substr((string) stream_socket_get_name($probe, false), strlen('127.0.0.1:'));
    fclose($probe);

    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/wp_server.php', (string) $port, (string) $delayMs, (string) json_encode($options)],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        return null;
    }
    for ($try = 0; $try < 50; $try++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if (is_resource($socket)) {
            fclose($socket);
            \WYSiteIWYG\ssrf_test_loopback_ports([$port]);

            return ['process' => $process, 'port' => $port, 'url' => 'http://127.0.0.1:' . $port . '/'];
        }
        usleep(100000);
    }
    stop_fixture_server(['process' => $process]);

    return null;
}

/** @param array{process:resource} $server */
function stop_fixture_server(array $server): void
{
    \WYSiteIWYG\ssrf_test_loopback_ports([]);
    $status = proc_get_status($server['process']);
    if (!empty($status['running'])) {
        proc_terminate($server['process'], 15);
        usleep(100000);
        $status = proc_get_status($server['process']);
        if (!empty($status['running'])) {
            proc_terminate($server['process'], 9);
        }
    }
    proc_close($server['process']);
}

/**
 * Crawl $url into a fresh scratch site with parallel downloads on or off.
 *
 * @return array{seconds:float, files:string[], result:array<string,mixed>}
 */
function crawl_fixture_site(string $url, bool $parallel, ?callable $transport = null): array
{
    $site = make_site();
    $importer = new \WYSiteIWYG\ExternalSiteImporter($site['root'], $site['edit']);
    if ($transport !== null) {
        $importer->setTransport($transport);
    }
    $importer->setParallelDownloads($parallel);
    $importer->setImageVariants('largest');
    $started = microtime(true);
    $job = $importer->startImportJob($url, 500, false, false, []);
    do {
        $step = $importer->runImportJob($job, 0);
    } while (!$step['done']);
    $seconds = microtime(true) - $started;

    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($site['root'], \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $path = substr($file->getPathname(), strlen($site['root']) + 1);
        if ($file->isFile() && !str_starts_with($path, 'edit/')) {
            $files[] = $path . ':' . md5((string) file_get_contents($file->getPathname()));
        }
    }
    sort($files);

    return ['seconds' => $seconds, 'files' => $files, 'result' => (array) $step['result']];
}
