<?php

declare(strict_types=1);

/*
 * Small load generator for a local instance (needs the curl extension).
 *
 *   php tools/loadtest.php http://127.0.0.1:8080 [requests] [concurrency]
 *
 * Cycles through a fixed mix of lookups and prints throughput, latency
 * percentiles and status code counts. Point it at localhost only.
 */

[$script, $base, $total, $concurrency] = array_pad($argv, 4, null);
if ($base === null || !preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?$#', $base)) {
    fwrite(STDERR, "Usage: php tools/loadtest.php http://127.0.0.1:PORT [requests=2000] [concurrency=8]\n");
    exit(2);
}
$total = (int) ($total ?? 2000);
$concurrency = (int) ($concurrency ?? 8);

$queries = ['OE', 'oe2', 'OE2FOX', 'DL/OE2FOX/P', 'W1AW', 'DL1ABC', 'VK9XX', 'KH6ABC', 'K', 'VE3ABC', 'JA1ABC', 'OE2FOX/MM', 'Q1ABC'];

$multi = curl_multi_init();
$started = [];
$latencies = [];
$statuses = [];
$sent = 0;

$add = static function () use (&$sent, $multi, $base, $queries, &$started): void {
    $handle = curl_init($base . '/api/v1/lookup?q=' . rawurlencode($queries[$sent % count($queries)]));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    curl_multi_add_handle($multi, $handle);
    $started[spl_object_id($handle)] = hrtime(true);
    $sent++;
};

$begin = hrtime(true);
for ($i = 0; $i < min($concurrency, $total); $i++) {
    $add();
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.1);
    while ($info = curl_multi_info_read($multi)) {
        $handle = $info['handle'];
        $latencies[] = (hrtime(true) - $started[spl_object_id($handle)]) / 1e6;
        $status = $info['result'] === CURLE_OK ? (string) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) : 'error';
        $statuses[$status] = ($statuses[$status] ?? 0) + 1;
        curl_multi_remove_handle($multi, $handle);
        if ($sent < $total) {
            $add();
        }
    }
} while ($running > 0 || $sent < $total);
$seconds = (hrtime(true) - $begin) / 1e9;

sort($latencies);
$percentile = static fn (float $p): float => $latencies[(int) min(count($latencies) - 1, floor($p * count($latencies)))];
ksort($statuses);
printf("requests     %d (concurrency %d)\n", count($latencies), $concurrency);
printf("duration     %.2f s\n", $seconds);
printf("throughput   %.0f req/s\n", count($latencies) / $seconds);
printf("latency ms   p50 %.1f  p95 %.1f  p99 %.1f  max %.1f\n", $percentile(0.50), $percentile(0.95), $percentile(0.99), end($latencies));
echo 'status       ', implode('  ', array_map(static fn ($s, $n) => "$s: $n", array_keys($statuses), $statuses)), "\n";
