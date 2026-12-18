<?php
/**
 * Progressive HTTP Concurrency Benchmark (1, 10, 25, 50, 100, 200, 300 concurrent requests).
 *
 * Uses PHP curl_multi (if curl extension loaded) or parallel stream_socket_client sockets
 * against a local authorized server (default http://127.0.0.1:8000/modules/home/index.php).
 */
declare(strict_types=1);

$targetHost = '127.0.0.1';
$targetPort = 8000;
$targetPath = $argv[1] ?? '/modules/home/index.php';
$levels = [1, 10, 25, 50, 100, 200, 300];

echo "Aapla Sarthi Progressive Concurrency Benchmark\n";
echo "Target: http://{$targetHost}:{$targetPort}{$targetPath}\n\n";
echo "| Concurrent | Total | Success (2xx/3xx) | Failed | Avg (ms) | P95 (ms) | P99 (ms) | Throughput (req/s) |\n";
echo "|---:|---:|---:|---:|---:|---:|---:|---:|\n";

foreach ($levels as $n) {
    $tStart = microtime(true);
    $sockets = [];
    $startTimes = [];
    $latencies = [];
    $ok = 0;
    $fail = 0;

    for ($i = 0; $i < $n; $i++) {
        $startTimes[$i] = microtime(true);
        $sock = @stream_socket_client("tcp://{$targetHost}:{$targetPort}", $errno, $errstr, 5, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if (!$sock) {
            $fail++;
            $latencies[] = (microtime(true) - $startTimes[$i]) * 1000;
            continue;
        }
        stream_set_blocking($sock, false);
        $req = "GET {$targetPath} HTTP/1.1\r\nHost: {$targetHost}:{$targetPort}\r\nConnection: close\r\n\r\n";
        @fwrite($sock, $req);
        $sockets[$i] = $sock;
    }

    $buffers = array_fill_keys(array_keys($sockets), '');
    $deadline = microtime(true) + 15.0;

    while ($sockets && microtime(true) < $deadline) {
        $read = $sockets;
        $write = null;
        $except = null;
        if (@stream_select($read, $write, $except, 0, 100000) > 0) {
            foreach ($read as $idx => $s) {
                $chunk = @fread($s, 8192);
                if ($chunk === '' || $chunk === false) {
                    if (feof($s)) {
                        $latencies[] = (microtime(true) - $startTimes[$idx]) * 1000;
                        $hdr = strtok($buffers[$idx], "\r\n") ?: '';
                        if (preg_match('/HTTP\/\d\.\d\s+(2\d\d|3\d\d)/', $hdr)) {
                            $ok++;
                        } else {
                            $fail++;
                        }
                        fclose($s);
                        unset($sockets[$idx]);
                    }
                } else {
                    $buffers[$idx] .= $chunk;
                }
            }
        }
    }

    foreach ($sockets as $idx => $s) {
        $fail++;
        $latencies[] = (microtime(true) - $startTimes[$idx]) * 1000;
        @fclose($s);
    }

    $elapsed = max(0.001, microtime(true) - $tStart);
    sort($latencies);
    $cnt = count($latencies);
    $avg = $cnt > 0 ? array_sum($latencies) / $cnt : 0.0;
    $p95 = $cnt > 0 ? $latencies[(int) floor(($cnt - 1) * 0.95)] : 0.0;
    $p99 = $cnt > 0 ? $latencies[(int) floor(($cnt - 1) * 0.99)] : 0.0;
    $rps = $n / $elapsed;

    printf("| %d | %d | %d | %d | %.1f | %.1f | %.1f | %.1f |\n", $n, $n, $ok, $fail, $avg, $p95, $p99, $rps);
}
