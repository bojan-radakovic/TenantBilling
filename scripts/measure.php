<?php

declare(strict_types=1);

/*
 * Sends usage events with a number of clients, each of which sends its next request when it has the answer.
 *   php measure.php <url> <key> <clients> <events per request> <seconds>
 */

[, $url, $key, $clients, $size, $seconds] = $argv;
$run = bin2hex(random_bytes(4));
$now = gmdate('Y-m-d\TH:i:s\Z');
$next = 0;
$times = [];
$multi = curl_multi_init();

$send = static function (CurlHandle $handle) use (&$next, $multi, $run, $now, $size): void {
    $events = [];
    for ($i = 0; $i < $size; ++$i) {
        $events[] = ['event_id' => $run.'-'.++$next, 'occurred_at' => $now, 'quantity' => 1];
    }
    curl_setopt($handle, \CURLOPT_POSTFIELDS, json_encode(['events' => $events], \JSON_THROW_ON_ERROR));
    curl_multi_add_handle($multi, $handle);
};

$start = microtime(true);
for ($i = 0; $i < $clients; ++$i) {
    $handle = curl_init($url.'/usage-events');
    curl_setopt_array($handle, [
        \CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$key, 'Content-Type: application/json'],
        \CURLOPT_RETURNTRANSFER => true,
    ]);
    $send($handle);
}
do {
    curl_multi_exec($multi, $active);
    while (false !== $done = curl_multi_info_read($multi)) {
        $handle = $done['handle'];
        if (202 !== $status = curl_getinfo($handle, \CURLINFO_RESPONSE_CODE)) {
            fwrite(\STDERR, "A request was answered with $status.\n");
            exit(1);
        }
        $times[] = 1000 * curl_getinfo($handle, \CURLINFO_TOTAL_TIME);
        curl_multi_remove_handle($multi, $handle);
        if (microtime(true) - $start < $seconds) {
            $send($handle);
            $active = 1;
        }
    }
    curl_multi_select($multi, 0.01);
} while ($active);
$took = microtime(true) - $start;

sort($times);
$count = count($times);
printf(
    "%4d event(s) per request, %2d clients: %6d requests/s, %7d events/s, half within %.1f ms, 99%% within %.1f ms\n",
    $size, $clients, $count / $took, $count * $size / $took, $times[intdiv($count, 2)], $times[intdiv($count * 99, 100)],
);
